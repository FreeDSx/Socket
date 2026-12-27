<?php

declare(strict_types=1);

/**
 * This file is part of the FreeDSx Socket package.
 *
 * (c) Chad Sikorra <Chad.Sikorra@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FreeDSx\Socket\Io;

use FreeDSx\EventLoop\EventLoop;
use FreeDSx\EventLoop\Exception\EventLoopException;
use FreeDSx\EventLoop\Exception\StreamReleasedException;
use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Exception\WriteTimeoutException;
use FreeDSx\Socket\SocketOptionsInterface;
use FreeDSx\Socket\Timeout\Deadline;
use FreeDSx\Socket\Timeout\PollBackoff;
use FreeDSx\Socket\Timeout\ReadDeadline;
use FreeDSx\Socket\Tls\Certificate;
use FreeDSx\Socket\Tls\PeerCertificate;
use FreeDSx\Socket\Transport;

use function extension_loaded;
use function fclose;
use function feof;
use function fread;
use function fwrite;
use function is_resource;
use function openssl_error_string;
use function sprintf;
use function stream_get_meta_data;
use function stream_set_blocking;
use function stream_set_read_buffer;
use function stream_socket_enable_crypto;
use function stream_socket_get_name;
use function stream_socket_recvfrom;
use function stream_socket_shutdown;
use function substr;

/**
 * Reads and writes one connection while other tasks of the event loop run.
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class EventLoopConnectionIo implements ConnectionIoInterface
{
    use SelectsReadable;

    /**
     * How many reads and writes that do not wait can run before the other tasks get a turn.
     */
    private const CALLS_PER_TURN = 4;

    /**
     * @var resource|null
     */
    private $stream;

    private bool $isEncrypted;

    private ?Certificate $peerCertificate;

    private ?SendBuffer $sendBuffer;

    private bool $isAwaitingData = false;

    private bool $isWriting = false;

    private int $callsThisTurn = 0;

    /**
     * @param resource $stream
     */
    public function __construct(
        $stream,
        private readonly SocketOptionsInterface $options,
        private readonly EventLoop $loop,
        private readonly ErrorCapture $errors = new ErrorCapture(),
    ) {
        $this->stream = $stream;
        $this->isEncrypted = $options->isUseSsl() && $options->getTransport() === Transport::Tcp;
        $this->peerCertificate = $this->isEncrypted
            ? PeerCertificate::captured($stream)
            : null;
        // Connecting with TLS drops a first connection while its stream stays in use.
        $this->sendBuffer = PHP_OS_FAMILY === 'Windows' && extension_loaded('sockets') && !$this->isEncrypted
            ? SendBuffer::of($stream)
            : null;
        stream_set_blocking(
            $stream,
            false,
        );
        // The loop cannot see bytes that PHP holds in a buffer of its own.
        stream_set_read_buffer(
            $stream,
            0,
        );
    }

    public function read(?float $timeout): string|false
    {
        $stream = $this->getStream();
        $deadline = ReadDeadline::start(
            $this->options->getTimeoutRead(),
            $timeout,
        );
        $this->giveWay();

        while ($this->stream !== null) {
            $data = $this->readAvailable();
            if ($data !== '') {
                return $data;
            }
            if ($this->hasReadToEnd($stream)) {
                return false;
            }
            $isReady = $this->awaitData(
                $stream,
                $deadline->remaining(),
            );
            // A read can miss the end of a TLS connection.
            if ($this->isEncrypted && $this->hasEnded($stream)) {
                return false;
            }
            if (!$isReady) {
                throw $deadline->exceeded();
            }
        }

        return false;
    }

    public function readAvailable(): string
    {
        $stream = $this->getStream();
        // What has arrived belongs to the task that waits for it.
        if ($this->isAwaitingData) {
            return '';
        }
        $data = @fread(
            $stream,
            $this->options->getBufferSize(),
        );

        return $data === false
            ? ''
            : $data;
    }

    public function write(string $data): void
    {
        $stream = $this->getStream();
        $this->startWriting();
        try {
            $this->giveWay();
            $this->writeAll(
                $stream,
                $data,
            );
        } finally {
            $this->isWriting = false;
        }
    }

    public function encrypt(bool $encrypt): void
    {
        $stream = $this->getStream();
        $this->throwIfAwaitingData();
        $this->startWriting();
        try {
            $this->completeHandshake(
                $stream,
                $encrypt,
            );
        } finally {
            $this->isWriting = false;
        }

        $this->isEncrypted = $encrypt;
        $this->peerCertificate = PeerCertificate::captured($stream);
    }

    public function isEncrypted(): bool
    {
        return $this->isEncrypted;
    }

    public function isConnected(): bool
    {
        if ($this->stream === null) {
            return false;
        }
        // The check could take bytes from the task that waits for them.
        if ($this->isAwaitingData) {
            return true;
        }

        // In PHP 8.2 feof is not accurate for checking a UNIX socket.
        return $this->options->getTransport() === Transport::Unix
            ? is_resource($this->stream)
            : !$this->hasEnded($this->stream);
    }

    public function getPeerCertificate(): ?Certificate
    {
        return $this->peerCertificate;
    }

    public function close(bool $shutdown): void
    {
        $stream = $this->getStream();
        $this->makeRoomToSend();
        $this->stream = null;
        $this->isEncrypted = false;
        $this->loop->release($stream);

        $shutdown
            ? stream_socket_shutdown(
                $stream,
                STREAM_SHUT_RDWR,
            )
            : fclose($stream);
    }

    /**
     * The loop can hold on to a stream that it waited on.
     */
    public function __destruct()
    {
        if ($this->stream !== null) {
            $this->makeRoomToSend();
            $this->loop->release($this->stream);
        }
    }

    /**
     * PHP on Windows stops every task for up to 500 ms when it closes a socket without room to send.
     */
    private function makeRoomToSend(): void
    {
        // The socket of a stream that was closed elsewhere can already belong to another connection.
        if (is_resource($this->stream)) {
            $this->sendBuffer?->raiseLimit();
        }
        // It keeps the stream open.
        $this->sendBuffer = null;
    }

    /**
     * PHP also reports an end after an empty datagram, but more can follow that.
     *
     * @param resource $stream
     */
    private function hasReadToEnd($stream): bool
    {
        // Calling feof here could take bytes out of sight of the wait that follows.
        return $this->options->getTransport() !== Transport::Udp
            && stream_get_meta_data($stream)['eof'];
    }

    /**
     * @param resource $stream
     */
    private function hasEnded($stream): bool
    {
        // Clears the TLS errors of other connections because PHP would take them for an error of this one.
        if ($this->isEncrypted) {
            openssl_error_string();
        }

        return @feof($stream);
    }

    /**
     * @throws ConnectionException
     */
    private function startWriting(): void
    {
        if ($this->isWriting) {
            throw new ConnectionException('Another task is still writing to the socket.');
        }

        $this->isWriting = true;
    }

    /**
     * @throws ConnectionException
     */
    private function throwIfAwaitingData(): void
    {
        if ($this->isAwaitingData) {
            throw new ConnectionException('Another task is already reading from the socket.');
        }
    }

    /**
     * @param resource $stream
     * @throws WriteTimeoutException|ConnectionException
     */
    private function writeAll(
        $stream,
        string $remaining,
    ): void {
        $timeout = $this->options->getTimeoutWrite() > 0
            ? $this->options->getTimeoutWrite()
            : $this->options->getTimeoutRead();
        $deadline = Deadline::after($timeout);
        $backoff = new PollBackoff();

        while (($left = $this->writeRemaining($stream, $remaining)) !== '') {
            $isStuck = $left === $remaining;
            if (!$isStuck) {
                $deadline = Deadline::after($timeout);
                $backoff->reset();
            }
            $remaining = $left;

            if (!$this->awaitRoom($stream, $deadline->remaining())) {
                throw new WriteTimeoutException(sprintf(
                    'The peer did not take the data within %d seconds.',
                    $timeout,
                ));
            }
            // A stream that is ready without taking anything would keep the CPU busy.
            if ($isStuck) {
                $this->loop->sleep($backoff->next() / 1_000_000);
            }
        }
    }

    /**
     * @param resource $stream
     * @throws ConnectionException
     */
    private function writeRemaining(
        $stream,
        string $remaining,
    ): string {
        if ($this->stream === null) {
            throw new ConnectionException('The socket was closed before all of the data was written.');
        }
        $written = $this->errors->run(
            'fwrite',
            static fn(): int|false => fwrite(
                $stream,
                $remaining,
            ),
        );

        if ($written === false || ($written === 0 && $this->isLost($stream))) {
            throw new ConnectionException(sprintf(
                'Unable to write to the socket. %s',
                $this->errors->message() ?: 'The connection was lost.',
            ));
        }

        return substr(
            $remaining,
            $written,
        );
    }

    /**
     * A TLS write to a lost connection can take nothing without an error, just like one to a full buffer.
     *
     * @param resource $stream
     */
    private function isLost($stream): bool
    {
        if ($this->errors->message() !== '') {
            return true;
        }
        if (!$this->isEncrypted) {
            return false;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            return self::failsToRead($stream);
        }
        $peerName = stream_socket_get_name(
            $stream,
            true,
        );

        return $peerName === false;
    }

    /**
     * Windows still gives the name of a peer that is gone, but its socket is ready to read and then fails to.
     *
     * @param resource $stream
     */
    private static function failsToRead($stream): bool
    {
        $ready = self::selectReadable(
            $stream,
            0.0,
        );
        if ($ready !== 1) {
            return false;
        }
        $data = stream_socket_recvfrom(
            $stream,
            1,
            STREAM_PEEK,
        );

        return $data === false;
    }

    /**
     * @param resource $stream
     * @throws ConnectionException
     */
    private function completeHandshake(
        $stream,
        bool $encrypt,
    ): void {
        $deadline = Deadline::after($this->options->getTimeoutHandshake());

        while (!$this->tryToEncrypt($stream, $encrypt)) {
            if (!$this->awaitData($stream, $deadline->remaining())) {
                $this->throwEncryptError(
                    $encrypt,
                    'The peer did not complete the handshake in time.',
                );
            }
            if ($this->stream === null) {
                $this->throwEncryptError(
                    $encrypt,
                    'The socket was closed.',
                );
            }
        }
    }

    /**
     * @param resource $stream
     * @return bool false when the handshake needs more from the peer.
     * @throws ConnectionException
     */
    private function tryToEncrypt(
        $stream,
        bool $encrypt,
    ): bool {
        // The handshake of another connection may have ended since the last try.
        PeerCertificate::forget($stream);
        $cryptoMethod = $this->options->getSslCryptoMethod();
        $result = $this->errors->run(
            'stream_socket_enable_crypto',
            static fn(): int|bool => stream_socket_enable_crypto(
                $stream,
                $encrypt,
                $cryptoMethod,
            ),
        );
        if ($result === true) {
            return true;
        }
        // On Windows PHP can report a failed handshake as one that needs more from the peer.
        if ($result === false || $this->errors->message() !== '' || feof($stream)) {
            $this->throwEncryptError(
                $encrypt,
                $this->errors->message() ?: 'The connection was lost.',
            );
        }

        return false;
    }

    /**
     * @throws ConnectionException
     */
    private function throwEncryptError(
        bool $encrypt,
        string $reason,
    ): never {
        throw new ConnectionException(sprintf(
            'Unable to %s encryption on TCP connection. %s',
            $encrypt ? 'enable' : 'disable',
            $reason,
        ));
    }

    /**
     * @param resource $stream
     * @return bool false when the timeout passes first.
     * @throws ConnectionException
     */
    private function awaitData(
        $stream,
        ?float $timeout,
    ): bool {
        $this->throwIfAwaitingData();
        // The stream can stay ready without giving anything.
        if ($timeout === 0.0) {
            return false;
        }

        $this->callsThisTurn = 0;
        $this->isAwaitingData = true;
        try {
            return $this->loop->awaitReadable(
                $stream,
                $timeout,
            );
        } catch (StreamReleasedException) {
            return true;
        } catch (EventLoopException $e) {
            $this->throwWaitError($e);
        } finally {
            $this->isAwaitingData = false;
        }
    }

    /**
     * @param resource $stream
     * @return bool false when the timeout passes first.
     * @throws ConnectionException
     */
    private function awaitRoom(
        $stream,
        ?float $timeout,
    ): bool {
        // The stream can stay ready without taking anything.
        if ($timeout === 0.0) {
            return false;
        }

        $this->callsThisTurn = 0;
        try {
            return $this->loop->awaitWritable(
                $stream,
                $timeout,
            );
        } catch (StreamReleasedException) {
            return true;
        } catch (EventLoopException $e) {
            $this->throwWaitError($e);
        }
    }

    private function giveWay(): void
    {
        if (++$this->callsThisTurn <= self::CALLS_PER_TURN) {
            return;
        }

        $this->callsThisTurn = 1;
        try {
            $this->loop->sleep(0.0);
        } catch (EventLoopException) {
            // Nothing waits for a turn outside of a task.
        }
    }

    /**
     * @throws ConnectionException
     */
    private function throwWaitError(EventLoopException $e): never
    {
        throw new ConnectionException(
            sprintf(
                'Unable to wait on the socket. %s',
                $e->getMessage(),
            ),
            previous: $e,
        );
    }

    /**
     * @return resource
     * @throws ConnectionException
     */
    private function getStream()
    {
        return $this->stream ?? throw new ConnectionException('The socket is not connected.');
    }
}
