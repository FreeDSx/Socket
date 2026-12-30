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

use FreeDSx\Socket\Datagram\Datagram;
use FreeDSx\Socket\Exception\AcceptException;
use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\SocketOptionsInterface;
use FreeDSx\Socket\Timeout\BlockingSelectEnforcer;
use FreeDSx\Socket\Timeout\PollBackoff;
use FreeDSx\Socket\Timeout\WriteTimeoutEnforcerInterface;
use FreeDSx\Socket\Tls\Certificate;
use FreeDSx\Socket\Tls\PeerCertificate;
use FreeDSx\Socket\Transport;

use function class_exists;
use function error_clear_last;
use function error_get_last;
use function fclose;
use function is_resource;
use function microtime;
use function min;
use function sprintf;
use function stream_set_blocking;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_shutdown;

/**
 * Waits by blocking the process, or only the current coroutine when something hooks the stream functions (such as Swoole).
 *
 * Selects and pauses are left unimported, since the JIT can bind an imported one before something else may hook it (such as Swoole).
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
readonly class BlockingIo implements IoInterface
{
    use ReceivesDatagrams;
    use SelectsReadable;

    /**
     * Bounds the accept call itself in seconds, since a coroutine-hooked accept without a timeout waits for a client.
     */
    private const ACCEPT_WAIT_SECONDS = 0.01;

    private const RECEIVE_WAIT_MICROSECONDS = 10_000;

    /**
     * The longest wait select accepts on every platform, in seconds.
     */
    private const MAX_WAIT_SECONDS = 86_400.0;

    /**
     * Bounds a polled receive in seconds, since a signal between two pauses goes unnoticed.
     */
    private const MAX_POLL_SECONDS = 1.0;

    public function __construct(
        private WriteTimeoutEnforcerInterface $writeTimeoutEnforcer = new BlockingSelectEnforcer(),
    ) {
    }

    public function connect(
        string $host,
        SocketOptionsInterface $options,
        $context,
    ) {
        $transport = $options->getTransport();
        $scheme = $transport === Transport::Tcp && $options->isUseSsl()
            ? 'ssl'
            : $transport->value;

        $uri = $scheme . '://' . $host;
        if ($transport !== Transport::Unix) {
            $uri .= ':' . $options->getPort();
        }

        $errorNumber = 0;
        $errorMessage = '';
        $stream = @stream_socket_client(
            $uri,
            $errorNumber,
            $errorMessage,
            $options->getTimeoutConnect(),
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($stream === false) {
            throw new ConnectionException(sprintf(
                'Unable to connect to %s: %s',
                $host,
                $errorMessage ?? '',
            ));
        }

        return $stream;
    }

    /**
     * Loads what an accept or receive needs up front, since it may have no descriptor left to load it with.
     */
    public function prepareListener(
        $listener,
        SocketOptionsInterface $options,
    ): void {
        class_exists(AcceptException::class);
        class_exists(BlockingConnectionIo::class);
        class_exists(Certificate::class);
        class_exists(PeerCertificate::class);
        class_exists(PollBackoff::class);
    }

    public function awaitClient(
        $listener,
        ?float $timeout,
    ): bool {
        $ready = self::selectListener(
            $listener,
            $timeout,
        );
        if ($ready === false && is_resource($listener)) {
            throw new AcceptException('Unable to wait for a client.');
        }

        return $ready === 1;
    }

    /**
     * Waiting before accepting is what tells a failure from a timeout.
     */
    public function accept(
        $listener,
        ?float $timeout,
    ) {
        PeerCertificate::forget($listener);
        $wait = self::cappedWait($timeout);
        $ready = self::selectReadable(
            $listener,
            $wait,
        );

        // A wait that fails, such as one a signal interrupts, falls back to waiting in the accept call.
        if ($ready === false) {
            $accepted = @stream_socket_accept(
                $listener,
                $wait ?? -1.0,
            );

            return is_resource($accepted)
                ? $accepted
                : null;
        }

        return $ready > 0
            ? $this->acceptWaitingClient($listener)
            : null;
    }

    public function receive(
        $listener,
        ?float $timeout,
        int $length,
    ): ?Datagram {
        $ready = self::selectListener(
            $listener,
            $timeout,
        );
        if ($ready === 0 || !is_resource($listener)) {
            return null;
        }

        return $ready === false
            ? $this->receiveByPolling(
                $listener,
                $timeout,
                $length,
            )
            : $this->takeDatagram(
                $listener,
                $length,
            );
    }

    public function closeListener(
        $listener,
        bool $shutdown,
    ): void {
        $shutdown
            ? stream_socket_shutdown(
                $listener,
                STREAM_SHUT_RDWR,
            )
            : fclose($listener);
    }

    public function attach(
        $stream,
        SocketOptionsInterface $options,
    ): ConnectionIoInterface {
        return new BlockingConnectionIo(
            $stream,
            $options,
            $this->writeTimeoutEnforcer,
        );
    }

    /**
     * @param resource $listener
     */
    private static function selectListener(
        $listener,
        ?float $timeout,
    ): int|false {
        $ready = self::selectReadable(
            $listener,
            self::cappedWait($timeout),
        );

        // Only a stream that select cannot watch fails again, unlike a wait that a signal interrupted.
        return $ready === false && is_resource($listener)
            ? self::selectReadable(
                $listener,
                0.0,
            )
            : $ready;
    }

    private static function cappedWait(?float $timeout): ?float
    {
        return $timeout === null
            ? null
            : min(
                $timeout,
                self::MAX_WAIT_SECONDS,
            );
    }

    /**
     * @param resource $listener
     * @param positive-int $length
     */
    private function receiveByPolling(
        $listener,
        ?float $timeout,
        int $length,
    ): ?Datagram {
        $deadline = microtime(true) + min(
            $timeout ?? self::MAX_POLL_SECONDS,
            self::MAX_POLL_SECONDS,
        );
        $backoff = new PollBackoff();

        do {
            $datagram = $this->takeDatagram(
                $listener,
                $length,
            );
            if ($datagram !== null || microtime(true) >= $deadline) {
                return $datagram;
            }
            // Unlike other pauses, this one reports that a signal cut it short.
            $isInterrupted = time_nanosleep(
                0,
                $backoff->next() * 1_000,
            ) !== true;
            $isUnwatchable = is_resource($listener) && self::selectReadable(
                $listener,
                0.0,
            ) === false;
        } while (!$isInterrupted && $isUnwatchable);

        return null;
    }

    /**
     * @param resource $listener
     * @param positive-int $length
     */
    private function takeDatagram(
        $listener,
        int $length,
    ): ?Datagram {
        stream_set_blocking(
            $listener,
            false,
        );
        // A coroutine-hooked receive waits even on a stream that does not block.
        stream_set_timeout(
            $listener,
            0,
            self::RECEIVE_WAIT_MICROSECONDS,
        );

        return self::receiveDatagram(
            $listener,
            $length,
        );
    }

    /**
     * @param resource $listener
     * @return resource|null
     * @throws AcceptException
     */
    private function acceptWaitingClient($listener)
    {
        error_clear_last();
        $accepted = @stream_socket_accept(
            $listener,
            self::ACCEPT_WAIT_SECONDS,
        );
        if (is_resource($accepted)) {
            return $accepted;
        }
        $reason = error_get_last()['message'] ?? 'unknown error';

        // Nothing left waiting means the client went elsewhere, such as to another process or a failed TLS handshake.
        $stillWaiting = self::selectReadable(
            $listener,
            0.0,
        );
        if ($stillWaiting !== 1) {
            return null;
        }

        throw new AcceptException(sprintf(
            'Unable to accept a waiting client: %s',
            $reason,
        ));
    }
}
