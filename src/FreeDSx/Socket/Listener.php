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

namespace FreeDSx\Socket;

use FreeDSx\Socket\Datagram\Datagram;
use FreeDSx\Socket\Exception\AcceptException;
use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Io\IoInterface;
use function is_finite;
use function sprintf;
use function stream_context_create;
use function stream_context_set_option;
use function stream_socket_server;
use function strtoupper;

/**
 * The stream a server is bound to.
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class Listener
{
    private bool $isClosed = false;

    /**
     * @param resource $stream
     */
    private function __construct(
        private $stream,
        private readonly IoInterface $io,
    ) {
    }

    /**
     * @param string $address The IP address, or the full path to a unix socket.
     * @throws ConnectionException
     */
    public static function bind(
        string $address,
        ?int $port,
        SocketServerOptions $options,
    ): self {
        $transport = $options->getTransport();
        $errorNumber = 0;
        $errorMessage = '';
        $stream = @stream_socket_server(
            self::uriFor(
                $address,
                $port,
                $options,
            ),
            $errorNumber,
            $errorMessage,
            $transport === Transport::Udp
                ? STREAM_SERVER_BIND
                : STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(self::contextOptions($options)),
        );

        if ($stream === false) {
            throw new ConnectionException(sprintf(
                'Unable to open %s socket (%s): %s',
                strtoupper($transport->value),
                $errorNumber ?? 0,
                $errorMessage ?? '',
            ));
        }

        return self::prepared(
            $stream,
            $options,
        );
    }

    /**
     * @throws ConnectionException
     */
    public static function openShared(
        string $id,
        SocketServerOptions $options,
    ): self {
        // Clients would be served without the encryption asked for.
        if ($options->isUseSsl()) {
            throw new ConnectionException(
                'A shared listener cannot use SSL while accepting. Encrypt each client after it is accepted.',
            );
        }

        $stream = SharedSocket::open($id);
        foreach (self::contextOptions($options) as $wrapper => $settings) {
            foreach ($settings as $name => $value) {
                stream_context_set_option(
                    $stream,
                    $wrapper,
                    $name,
                    $value,
                );
            }
        }

        return self::prepared(
            $stream,
            $options,
        );
    }

    /**
     * @throws ConnectionException
     */
    public function shareWith(int $processId): SharedSocket
    {
        return SharedSocket::forProcess(
            $processId,
            $this->stream,
        );
    }

    /**
     * @param float $timeout In seconds, without limit when negative.
     * @throws AcceptException
     */
    public function awaitClient(float $timeout): bool
    {
        return $this->io->awaitClient(
            $this->stream,
            self::limitOf($timeout),
        );
    }

    /**
     * @param float $timeout In seconds, without limit when negative.
     * @return resource|null
     * @throws AcceptException
     */
    public function accept(float $timeout)
    {
        return $this->io->accept(
            $this->stream,
            self::limitOf($timeout),
        );
    }

    /**
     * @param float $timeout In seconds, without limit when negative.
     * @param positive-int $length
     */
    public function receive(
        float $timeout,
        int $length,
    ): ?Datagram {
        return $this->io->receive(
            $this->stream,
            self::limitOf($timeout),
            $length,
        );
    }

    /**
     * @param bool $shutdown False closes only this process's FD copy without affecting shared socket state.
     */
    public function close(bool $shutdown): void
    {
        $this->isClosed = true;
        $this->io->closeListener(
            $this->stream,
            $shutdown,
        );
    }

    /**
     * An event loop can hold on to a listener that it waited on.
     */
    public function __destruct()
    {
        if (!$this->isClosed) {
            $this->close(shutdown: false);
        }
    }

    /**
     * @param resource $stream
     * @throws ConnectionException
     */
    private static function prepared(
        $stream,
        SocketServerOptions $options,
    ): self {
        $io = $options->getIo();
        $io->prepareListener(
            $stream,
            $options,
        );

        return new self(
            $stream,
            $io,
        );
    }

    /**
     * @return array{ssl: array<string, mixed>, socket: array<string, bool|int>}
     */
    private static function contextOptions(SocketServerOptions $options): array
    {
        return [
            'ssl' => $options->toStreamContextSslOptions(),
            'socket' => $options->toStreamContextSocketOptions(),
        ];
    }

    private static function limitOf(float $timeout): ?float
    {
        return $timeout < 0 || !is_finite($timeout)
            ? null
            : $timeout;
    }

    /**
     * @throws ConnectionException
     */
    private static function uriFor(
        string $address,
        ?int $port,
        SocketServerOptions $options,
    ): string {
        $transport = $options->getTransport();

        if ($transport === Transport::Unix) {
            return $transport->value . '://' . $address;
        }
        if ($port === null) {
            throw new ConnectionException('The port must be set if not using a unix based socket.');
        }

        $scheme = $transport === Transport::Tcp && $options->isUseSsl()
            ? 'ssl'
            : $transport->value;

        return $scheme . '://' . $address . ':' . $port;
    }
}
