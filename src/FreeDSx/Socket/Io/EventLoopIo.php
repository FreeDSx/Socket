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
use FreeDSx\Socket\Datagram\Datagram;
use FreeDSx\Socket\Exception\AcceptException;
use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Exception\IdleTimeoutException;
use FreeDSx\Socket\Exception\ReadTimeoutException;
use FreeDSx\Socket\Exception\WriteTimeoutException;
use FreeDSx\Socket\SocketOptionsInterface;
use FreeDSx\Socket\Timeout\Deadline;
use FreeDSx\Socket\Timeout\PollBackoff;
use FreeDSx\Socket\Timeout\ReadDeadline;
use FreeDSx\Socket\Tls\Certificate;
use FreeDSx\Socket\Tls\PeerCertificate;
use FreeDSx\Socket\Transport;

use function class_exists;
use function extension_loaded;
use function fclose;
use function filter_var;
use function gethostbynamel;
use function is_resource;
use function rtrim;
use function sprintf;
use function stream_context_set_option;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_shutdown;
use function trim;

/**
 * Lets the other tasks of an event loop run during every wait except looking up the address of a host.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
final readonly class EventLoopIo implements IoInterface
{
    use ReceivesDatagrams;
    use SelectsReadable;

    /**
     * Autoloading fails once a process is out of file descriptors.
     */
    private const NEEDED_ANYTIME = [
        AcceptException::class,
        Certificate::class,
        Deadline::class,
        ErrorCapture::class,
        EventLoopConnectionIo::class,
        IdleTimeoutException::class,
        PeerCertificate::class,
        PollBackoff::class,
        ReadDeadline::class,
        ReadTimeoutException::class,
        SendBuffer::class,
        WriteTimeoutException::class,
    ];

    public function __construct(private EventLoop $loop)
    {
    }

    public function connect(
        string $host,
        SocketOptionsInterface $options,
        $context,
    ) {
        // PHP would check the certificate against the address that it reaches.
        if ($options->getSslPeerName() === null) {
            stream_context_set_option(
                $context,
                'ssl',
                'peer_name',
                rtrim(
                    self::withoutBrackets($host),
                    '.',
                ),
            );
        }

        $stream = $this->openConnection(
            $host,
            $options,
            $context,
        );
        if ($options->getTransport() !== Transport::Tcp || !$options->isUseSsl()) {
            return $stream;
        }

        $connection = $this->attach(
            $stream,
            $options,
        );
        try {
            $connection->encrypt(true);
        } catch (ConnectionException $e) {
            $connection->close(shutdown: false);

            throw $e;
        }

        return $stream;
    }

    public function prepareListener(
        $listener,
        SocketOptionsInterface $options,
    ): void {
        if ($options->getTransport() === Transport::Tcp) {
            self::throwIfUnableToServe($options);
        }

        stream_set_blocking(
            $listener,
            false,
        );
        // A read never returns while the client keeps asking to renegotiate.
        stream_context_set_option(
            $listener,
            'ssl',
            'reneg_limit_callback',
            self::cutOff(...),
        );
        foreach (self::NEEDED_ANYTIME as $class) {
            class_exists($class);
        }
    }

    public function accept(
        $listener,
        ?float $timeout,
    ) {
        // A wait for each client would let all of the other tasks run in between.
        if (!$this->hasClientThisTurn($listener) && !$this->awaitArrival($listener, $timeout)) {
            return null;
        }

        $errors = new ErrorCapture();
        $accepted = $errors->run(
            'stream_socket_accept',
            static fn() => stream_socket_accept(
                $listener,
                0.0,
            ),
        );
        if (is_resource($accepted)) {
            return $accepted;
        }

        // Nothing left waiting means the client went elsewhere, such as to another process.
        if (!$this->awaitArrival($listener, 0.0)) {
            return null;
        }

        throw new AcceptException(sprintf(
            'Unable to accept a waiting client: %s',
            $errors->message(),
        ));
    }

    public function receive(
        $listener,
        ?float $timeout,
        int $length,
    ): ?Datagram {
        if (!$this->awaitArrival($listener, $timeout)) {
            return null;
        }

        return self::receiveDatagram(
            $listener,
            $length,
        );
    }

    public function closeListener(
        $listener,
        bool $shutdown,
    ): void {
        $this->loop->release($listener);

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
        return new EventLoopConnectionIo(
            $stream,
            $options,
            $this->loop,
        );
    }

    /**
     * @throws ConnectionException
     */
    private static function throwIfUnableToServe(SocketOptionsInterface $options): void
    {
        if ($options->isUseSsl()) {
            throw new ConnectionException(
                'A server on an event loop cannot use SSL while accepting. Encrypt each client after it is accepted.',
            );
        }
        // Closing a client that does not read would stop every other client for a while.
        if (PHP_OS_FAMILY === 'Windows' && !extension_loaded('sockets')) {
            throw new ConnectionException('A server on an event loop needs the sockets extension on Windows.');
        }
    }

    /**
     * @param resource $client
     */
    private static function cutOff($client): void
    {
        stream_socket_shutdown(
            $client,
            STREAM_SHUT_RDWR,
        );
    }

    /**
     * @param resource $context
     * @return resource
     * @throws ConnectionException
     */
    private function openConnection(
        string $host,
        SocketOptionsInterface $options,
        $context,
    ) {
        $deadline = Deadline::after($options->getTimeoutConnect());
        $addresses = self::addressesOf(
            $host,
            $options,
        );
        // A unix socket connects at once, and an abstract one has no name to check.
        $isUnix = $options->getTransport() === Transport::Unix;

        foreach ($addresses as $address) {
            $stream = @stream_socket_client(
                self::uriFor(
                    $address,
                    $options,
                ),
                $errorNumber,
                $errorMessage,
                flags: STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
                context: $context,
            );
            // PHP has already tried every address when a name fails at once.
            if ($stream === false && $address === $host) {
                self::throwConnectError(
                    $host,
                    $errorMessage ?? '',
                );
            }
            if ($stream !== false && ($isUnix || $this->awaitConnection($host, $stream, $deadline))) {
                return $stream;
            }
        }

        self::throwConnectError(
            $host,
            'The connection was refused or the host cannot be reached.',
        );
    }

    /**
     * @throws ConnectionException
     */
    private static function throwConnectError(
        string $host,
        string $reason,
    ): never {
        throw new ConnectionException(sprintf(
            'Unable to connect to %s: %s',
            $host,
            $reason,
        ));
    }

    /**
     * The name of the host, then its IPv4 addresses because PHP does not go on after one that refuses.
     *
     * @return iterable<string>
     */
    private static function addressesOf(
        string $host,
        SocketOptionsInterface $options,
    ): iterable {
        yield $host;

        $address = self::withoutBrackets($host);
        if ($options->getTransport() !== Transport::Tcp || filter_var($address, FILTER_VALIDATE_IP) !== false) {
            return;
        }

        yield from gethostbynamel($host) ?: [];
    }

    private static function withoutBrackets(string $host): string
    {
        return trim(
            $host,
            '[]',
        );
    }

    private static function uriFor(
        string $address,
        SocketOptionsInterface $options,
    ): string {
        $transport = $options->getTransport();
        $uri = $transport->value . '://' . $address;

        return $transport === Transport::Unix
            ? $uri
            : $uri . ':' . $options->getPort();
    }

    /**
     * @param resource $stream
     * @return bool false when the address cannot be reached.
     * @throws ConnectionException
     */
    private function awaitConnection(
        string $host,
        $stream,
        Deadline $deadline,
    ): bool {
        stream_set_blocking(
            $stream,
            false,
        );
        try {
            $isInTime = $this->loop->awaitWritable(
                $stream,
                $deadline->remaining(),
            );
        } catch (EventLoopException $e) {
            throw new ConnectionException(
                sprintf(
                    'Unable to wait on the socket. %s',
                    $e->getMessage(),
                ),
                previous: $e,
            );
        }
        // The only sign of a failed connection.
        if ($isInTime && stream_socket_get_name($stream, true) !== false) {
            return true;
        }

        $this->loop->release($stream);
        if (!$isInTime) {
            self::throwConnectError(
                $host,
                'The connection timed out.',
            );
        }

        return false;
    }

    /**
     * @param resource $listener
     */
    private function hasClientThisTurn($listener): bool
    {
        if ($this->loop->isTurnOver()) {
            return false;
        }

        $ready = (new ErrorCapture())->run(
            'stream_select',
            static fn(): int|false => self::selectReadable(
                $listener,
                0.0,
            ),
        );

        return $ready === 1;
    }

    /**
     * @param resource $listener
     * @return bool false when nothing arrives in time or another task closes the listener.
     * @throws AcceptException
     */
    private function awaitArrival(
        $listener,
        ?float $timeout,
    ): bool {
        try {
            return $this->loop->awaitReadable(
                $listener,
                $timeout,
            );
        } catch (StreamReleasedException) {
            return false;
        } catch (EventLoopException $e) {
            throw new AcceptException(
                sprintf(
                    'Unable to wait on the listener. %s',
                    $e->getMessage(),
                ),
                previous: $e,
            );
        }
    }
}
