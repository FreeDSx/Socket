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

use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Exception\IdleTimeoutException;
use FreeDSx\Socket\Exception\ReadTimeoutException;
use FreeDSx\Socket\Exception\WriteTimeoutException;
use FreeDSx\Socket\SocketOptionsInterface;
use FreeDSx\Socket\Timeout\PollBackoff;
use FreeDSx\Socket\Timeout\ReadDeadline;
use FreeDSx\Socket\Timeout\ThrowsWriteError;
use FreeDSx\Socket\Timeout\WriteTimeoutEnforcerInterface;
use FreeDSx\Socket\Tls\Certificate;
use FreeDSx\Socket\Tls\PeerCertificate;
use FreeDSx\Socket\Transport;

use function error_clear_last;
use function error_get_last;
use function fclose;
use function feof;
use function fmod;
use function fread;
use function fwrite;
use function is_resource;
use function max;
use function min;
use function sprintf;
use function stream_get_meta_data;
use function stream_set_blocking;
use function stream_set_timeout;
use function stream_socket_enable_crypto;
use function stream_socket_shutdown;
use function strlen;

/**
 * Reads and writes one connection with calls that block until they are done.
 *
 * Functions that wait are left unimported, since the JIT can bind an imported one before something else may hook it (such as Swoole).
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class BlockingConnectionIo implements ConnectionIoInterface
{
    use SelectsReadable;
    use ThrowsWriteError;

    private const MICROSECONDS_PER_SECOND = 1_000_000;

    private const MINIMUM_STREAM_TIMEOUT = 0.001;

    /**
     * The longest a read waits on its own socket to give other work a turn, in microseconds.
     */
    private const GIVE_WAY_MICROSECONDS = 1_000;

    /**
     * The longest one select waits for a read, which bounds how late a signal handler queued just before it runs.
     */
    private const READ_WAIT_SECONDS = 1.0;

    /**
     * @var resource|null
     */
    private $stream;

    private bool $isEncrypted;

    private ?Certificate $peerCertificate;

    private bool $skippedLastWait = false;

    /**
     * @param resource $stream
     */
    public function __construct(
        $stream,
        private readonly SocketOptionsInterface $options,
        private readonly WriteTimeoutEnforcerInterface $writeTimeoutEnforcer,
    ) {
        $this->stream = $stream;
        $this->isEncrypted = $options->isUseSsl();
        $this->peerCertificate = $this->isEncrypted
            ? PeerCertificate::captured($stream)
            : null;
        $this->restoreReadTimeout();
    }

    public function read(?float $timeout): string|false
    {
        $stream = $this->getStream();
        $taken = $this->takeWithoutWaiting($stream);
        if ($taken !== '') {
            return $taken;
        }

        return $this->readBlocking(
            $stream,
            ReadDeadline::start(
                $this->options->getTimeoutRead(),
                $timeout,
            ),
        );
    }

    public function readAvailable(): string
    {
        return $this->readWithoutBlocking($this->getStream());
    }

    public function write(string $data): void
    {
        $timeout = $this->options->getTimeoutWrite();
        $stream = $this->getStream();

        if ($timeout <= 0) {
            $this->writeWithinReadTimeout(
                $stream,
                $data,
            );

            return;
        }

        $this->writeTimeoutEnforcer->write(
            $stream,
            $data,
            $timeout,
        );
    }

    /**
     * The stream is left blocking, as a write without a timeout sends only part of its data otherwise.
     */
    public function encrypt(bool $encrypt): void
    {
        $stream = $this->getStream();
        PeerCertificate::forget($stream);

        stream_set_blocking(
            $stream,
            true,
        );
        // Bounded on its own, since the read timeout belongs to an idle session and can be far longer.
        stream_set_timeout(
            $stream,
            $this->options->getTimeoutHandshake(),
        );

        // Suppressed so a peer that stalls the handshake cannot make the process write to stderr.
        $result = @stream_socket_enable_crypto(
            $stream,
            $encrypt,
            $this->options->getSslCryptoMethod(),
        );
        $lastError = error_get_last();

        $this->restoreReadTimeout();

        if ($result !== true) {
            throw new ConnectionException(sprintf(
                'Unable to %s encryption on TCP connection. %s',
                $encrypt ? 'enable' : 'disable',
                $lastError['message'] ?? '',
            ));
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

        // In PHP 8.2 feof is not accurate for checking a UNIX socket.
        return $this->options->getTransport() === Transport::Unix
            ? is_resource($this->stream)
            : !@feof($this->stream);
    }

    public function getPeerCertificate(): ?Certificate
    {
        return $this->peerCertificate;
    }

    public function close(bool $shutdown): void
    {
        $stream = $this->getStream();
        $shutdown
            ? stream_socket_shutdown(
                $stream,
                STREAM_SHUT_RDWR,
            )
            : fclose($stream);
        $this->stream = null;
        $this->isEncrypted = false;
    }

    /**
     * The read timeout also ends a blocking write, which then returns with only part of the data sent.
     *
     * @param resource $stream
     * @throws WriteTimeoutException|ConnectionException
     */
    private function writeWithinReadTimeout(
        $stream,
        string $data,
    ): void {
        error_clear_last();
        $written = @fwrite(
            $stream,
            $data,
        );
        if ($written === strlen($data)) {
            return;
        }
        if (!is_resource($stream) || !stream_get_meta_data($stream)['timed_out']) {
            $this->throwWriteError();
        }

        $this->restoreReadTimeout();

        throw new WriteTimeoutException(sprintf(
            'The peer did not take the data within the read timeout of %d seconds.',
            $this->options->getTimeoutRead(),
        ));
    }

    /**
     * Takes bytes that are already here, or an empty string when the read has to wait for more.
     *
     * @param resource $stream
     */
    private function takeWithoutWaiting($stream): string
    {
        $held = stream_get_meta_data($stream)['unread_bytes'];
        if ($held > 0) {
            return $this->readWithoutBlocking(
                $stream,
                min(
                    $held,
                    $this->options->getBufferSize(),
                ),
            );
        }
        if (!$this->isEncrypted) {
            return '';
        }

        // Select cannot see bytes TLS has already decrypted.
        $taken = $this->readWithoutBlocking($stream);
        if ($taken !== '') {
            $this->giveWayOnTheSecondReadWithoutWaiting($stream);
        }

        return $taken;
    }

    /**
     * Gives other work a turn on the second read in a row that did not wait, by briefly waiting on this socket.
     *
     * @param resource $stream
     */
    private function giveWayOnTheSecondReadWithoutWaiting($stream): void
    {
        if (!$this->skippedLastWait) {
            $this->skippedLastWait = true;

            return;
        }
        $this->skippedLastWait = false;

        // A read select would return at once for bytes PHP already holds.
        $read = [];
        $write = [$stream];
        $except = [];
        @stream_select(
            $read,
            $write,
            $except,
            0,
            self::GIVE_WAY_MICROSECONDS,
        );
    }

    /**
     * A timeout given for the read also bounds the stream, which a partial TLS record would otherwise hold.
     *
     * @param resource $stream
     * @throws IdleTimeoutException|ReadTimeoutException
     */
    private function readBlocking(
        $stream,
        ReadDeadline $deadline,
    ): string|false {
        $isSelectable = $this->awaitReadable(
            $stream,
            $deadline,
        );
        if (!$isSelectable) {
            return $this->readByPolling(
                $stream,
                $deadline,
            );
        }
        $streamTimeout = $deadline->streamTimeout();
        if ($streamTimeout === null) {
            return $this->fetch(
                $stream,
                $deadline,
            );
        }

        $this->setReadTimeout(
            $stream,
            $streamTimeout,
        );
        try {
            return $this->fetch(
                $stream,
                $deadline,
            );
        } finally {
            $this->restoreReadTimeout();
        }
    }

    /**
     * @param resource $stream
     * @throws IdleTimeoutException|ReadTimeoutException
     */
    private function fetch(
        $stream,
        ReadDeadline $deadline,
    ): string|false {
        stream_set_blocking(
            $stream,
            true,
        );
        $data = @fread(
            $stream,
            $this->options->getBufferSize(),
        );

        // A blocking read yields no bytes on either a peer disconnect (feof, empty string) or a read timeout
        // (false). Only the timeout case sets the timed_out meta flag, which distinguishes the two.
        if (($data === '' || $data === false) && $this->hasReadTimedOut($stream, $deadline)) {
            $this->restoreReadTimeout();

            throw $deadline->exceeded();
        }

        return $data === ''
            ? false
            : $data;
    }

    /**
     * Take whatever is already buffered without waiting.
     *
     * @param resource $stream
     * @param positive-int|null $length The most bytes to take, the buffer size when null.
     * @return string Whatever is in the buffer. Empty string when nothing is.
     */
    private function readWithoutBlocking(
        $stream,
        ?int $length = null,
    ): string {
        stream_set_blocking(
            $stream,
            false,
        );

        $data = @fread(
            $stream,
            $length ?? $this->options->getBufferSize(),
        );

        stream_set_blocking(
            $stream,
            true,
        );

        return $data === false
            ? ''
            : $data;
    }

    /**
     * Wait for the socket to become readable. This enforces the deadline that the blocking read would.
     *
     * Waiting here returns on EINTR and lets the caller run its signal handlers.
     *
     * @param resource $stream
     * @return bool false when a select cannot watch the stream, as past FD_SETSIZE or once it is closed.
     * @throws IdleTimeoutException|ReadTimeoutException
     */
    private function awaitReadable(
        $stream,
        ReadDeadline $deadline,
    ): bool {
        if (!$this->skippedLastWait && self::selectReadable($stream, 0.0) > 0) {
            $this->skippedLastWait = true;

            return true;
        }
        $this->skippedLastWait = false;

        return $this->selectUntilReadable(
            $stream,
            $deadline,
        );
    }

    /**
     * Selects until the stream is readable or the deadline passes, returning false when a select cannot watch it.
     *
     * @param resource $stream
     * @throws IdleTimeoutException|ReadTimeoutException
     */
    private function selectUntilReadable(
        $stream,
        ReadDeadline $deadline,
    ): bool {
        while (true) {
            $ready = self::selectReadable(
                $stream,
                min(
                    $deadline->remaining() ?? self::READ_WAIT_SECONDS,
                    self::READ_WAIT_SECONDS,
                ),
            );
            if ($ready === false && is_resource($stream)) {
                $ready = self::selectReadable(
                    $stream,
                    0.0,
                );
            }
            if ($ready === false || !is_resource($stream)) {
                return false;
            }
            if ($ready > 0) {
                return true;
            }
            if ($deadline->hasPassed()) {
                throw $deadline->exceeded();
            }
        }
    }

    /**
     * Reads by retrying without blocking, for a stream a select cannot watch.
     *
     * @param resource $stream
     * @throws IdleTimeoutException|ReadTimeoutException
     */
    private function readByPolling(
        $stream,
        ReadDeadline $deadline,
    ): string|false {
        if (!is_resource($stream)) {
            return false;
        }
        stream_set_blocking(
            $stream,
            false,
        );

        try {
            return $this->pollForData(
                $stream,
                $deadline,
            );
        } finally {
            if (is_resource($stream)) {
                stream_set_blocking(
                    $stream,
                    true,
                );
            }
        }
    }

    /**
     * @param resource $stream
     * @throws IdleTimeoutException|ReadTimeoutException
     */
    private function pollForData(
        $stream,
        ReadDeadline $deadline,
    ): string|false {
        $backoff = new PollBackoff();

        while (is_resource($stream)) {
            $data = @fread(
                $stream,
                $this->options->getBufferSize(),
            );
            if ($data !== false && $data !== '') {
                return $data;
            }
            if (feof($stream)) {
                return false;
            }
            if ($deadline->hasPassed()) {
                throw $deadline->exceeded();
            }
            usleep($backoff->next());
        }

        return false;
    }

    /**
     * @param resource $stream
     */
    private function hasReadTimedOut(
        $stream,
        ReadDeadline $deadline,
    ): bool {
        return $deadline->isBounded()
            && stream_get_meta_data($stream)['timed_out'] === true;
    }

    /**
     * Never below a millisecond, since a stream timeout of zero waits without limit on TLS.
     *
     * @param resource $stream
     */
    private function setReadTimeout(
        $stream,
        float $seconds,
    ): void {
        $seconds = max(
            self::MINIMUM_STREAM_TIMEOUT,
            $seconds,
        );

        stream_set_timeout(
            $stream,
            (int) $seconds,
            (int) (fmod(
                $seconds,
                1.0,
            ) * self::MICROSECONDS_PER_SECOND),
        );
    }

    /**
     * Also clears the flag of a timeout that passed, which PHP would still report for a later failure.
     */
    private function restoreReadTimeout(): void
    {
        $timeout = $this->options->getTimeoutRead();

        // A timeout of zero ends a write once the socket is full, unlike a negative one.
        stream_set_timeout(
            $this->getStream(),
            $timeout > 0
                ? $timeout
                : -1,
        );
    }

    /**
     * @return resource
     * @throws ConnectionException
     */
    private function getStream()
    {
        if ($this->stream === null) {
            throw new ConnectionException('The socket is not connected.');
        }

        return $this->stream;
    }
}
