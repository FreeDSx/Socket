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
            stream_context_create([
                'ssl' => $options->toStreamContextSslOptions(),
                'socket' => $options->toStreamContextSocketOptions(),
            ]),
        );

        if ($stream === false) {
            throw new ConnectionException(sprintf(
                'Unable to open %s socket (%s): %s',
                strtoupper($transport->value),
                $errorNumber ?? 0,
                $errorMessage ?? '',
            ));
        }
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
