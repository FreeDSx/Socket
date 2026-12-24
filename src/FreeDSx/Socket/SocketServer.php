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

use FreeDSx\Socket\Exception\AcceptException;
use FreeDSx\Socket\Exception\ConnectionException;
use function array_filter;
use function array_values;
use function class_exists;
use function fclose;
use function is_finite;
use function is_string;
use function sprintf;
use function stream_context_create;
use function stream_set_blocking;
use function stream_socket_recvfrom;
use function stream_socket_server;
use function stream_socket_shutdown;

/**
 * TCP/UDP/UNIX socket server to accept client connections.
 */
class SocketServer extends Socket
{
    /**
     * @var list<Socket>
     */
    protected array $clients = [];

    public function __construct(?SocketServerOptions $options = null)
    {
        parent::__construct(null, $options ?? new SocketServerOptions());
    }

    public function getOptions(): SocketServerOptions
    {
        \assert($this->options instanceof SocketServerOptions);

        return $this->options;
    }

    /**
     * Adds the socket-level options, which only a listening socket has any use for.
     *
     * @return resource
     */
    protected function createSocketContext()
    {
        $this->context = stream_context_create([
            'ssl' => $this->options->toStreamContextSslOptions(),
            'socket' => $this->getOptions()->toStreamContextSocketOptions(),
        ]);

        return $this->context;
    }

    /**
     * Create the socket server and bind to a specific port to listen for clients.
     *
     * @throws ConnectionException
     */
    public function listen(
        string $ip,
        ?int $port,
    ): static {
        $transport = $this->options->getTransport();

        $flags = STREAM_SERVER_BIND;
        if ($transport !== Transport::Udp) {
            $flags |= STREAM_SERVER_LISTEN;
        }

        $scheme = $transport === Transport::Tcp && $this->options->isUseSsl()
            ? 'ssl'
            : $transport->value;

        if ($transport !== Transport::Unix && $port === null) {
            throw new ConnectionException('The port must be set if not using a unix based socket.');
        }

        $uri = $scheme . '://' . $ip;
        if ($port !== null && $transport !== Transport::Unix) {
            $uri .= ':' . $port;
        }

        $errorNumber = 0;
        $errorMessage = '';
        $socket = @stream_socket_server(
            $uri,
            $errorNumber,
            $errorMessage,
            $flags,
            $this->createSocketContext(),
        );

        if ($socket === false) {
            throw new ConnectionException(sprintf(
                'Unable to open %s socket (%s): %s',
                \strtoupper($this->options->getTransport()->value),
                $errorNumber ?? 0,
                $errorMessage ?? '',
            ));
        }
        $this->socket = $socket;
        $this->options->getIo()->prepareListener($socket);
        // An accepted client may take the last descriptor, leaving none to load this with.
        class_exists(SocketAddress::class);

        return $this;
    }

    /**
     * Waits up to the timeout in seconds for a client, without limit when negative, or returns null when none arrives.
     *
     * @throws AcceptException when a waiting client cannot be accepted, which a caller should back off from.
     */
    public function accept(float $timeout = -1.0): ?Socket
    {
        if ($this->socket === null || $this->options->getTransport() === Transport::Udp) {
            return null;
        }

        $isUnbounded = $timeout < 0 || !is_finite($timeout);
        $accepted = $this->options->getIo()->accept(
            $this->socket,
            $isUnbounded
                ? null
                : $timeout,
        );
        if ($accepted === null) {
            return null;
        }

        $client = new Socket(
            $accepted,
            self::optionsForAcceptedClient($this->getOptions()),
        );
        $this->clients[] = $client;

        return $client;
    }

    /**
     * @param bool $shutdown False closes only this process's FD copy without affecting shared socket state.
     */
    public function close(bool $shutdown = true): static
    {
        if ($this->socket !== null) {
            $shutdown
                ? stream_socket_shutdown(
                    $this->socket,
                    STREAM_SHUT_RDWR,
                )
                : fclose($this->socket);
        }
        $this->socket = null;
        $this->context = null;

        return $this;
    }

    private static function optionsForAcceptedClient(SocketServerOptions $server): SocketOptionsInterface
    {
        $clone = clone $server;
        $clone->setTimeoutRead($server->getIdleTimeout());
        $clone->setTimeoutWrite($server->getWriteTimeout());

        return $clone;
    }

    /**
     * Receive data from a UDP based socket. Optionally get the IP address the data was received from.
     *
     * @param-out string|null $ipAddress
     * @todo Buffer size should be adjustable. Max UDP packet size is 65507. Currently this avoids possible truncation.
     */
    public function receive(?string &$ipAddress = null): ?string
    {
        if ($this->socket === null) {
            throw new ConnectionException('The socket is not connected.');
        }
        stream_set_blocking(
            $this->socket,
            true,
        );

        $received = null;
        $data = stream_socket_recvfrom(
            $this->socket,
            65507,
            0,
            $received,
        );
        $ipAddress = is_string($received)
            ? $received
            : null;

        return $data === false
            ? null
            : $data;
    }

    /**
     * @return list<Socket>
     */
    public function getClients(): array
    {
        return $this->clients;
    }

    public function removeClient(Socket $socket): void
    {
        $this->clients = array_values(array_filter(
            $this->clients,
            fn (Socket $client): bool => $client !== $socket,
        ));
    }

    /**
     * Create the socket server. Binds and listens on a specific port.
     *
     * @throws ConnectionException
     */
    public static function bind(
        string $ip,
        ?int $port,
        ?SocketServerOptions $options = null,
    ): SocketServer {
        return (new self($options))->listen(
            $ip,
            $port
        );
    }

    /**
     * Create a TCP based socket server.
     *
     * @throws ConnectionException
     */
    public static function bindTcp(
        string $ip,
        int $port,
        SocketServerOptions $options = new SocketServerOptions(),
    ): SocketServer {
        $options->setTransport(Transport::Tcp);

        return self::bind(
            $ip,
            $port,
            $options,
        );
    }

    /**
     * Create a UDP based socket server.
     *
     * @throws ConnectionException
     */
    public static function bindUdp(
        string $ip,
        int $port,
        SocketServerOptions $options = new SocketServerOptions(),
    ): SocketServer {
        $options->setTransport(Transport::Udp);

        return self::bind(
            $ip,
            $port,
            $options,
        );
    }

    /**
     * Create a UNIX based socket server.
     *
     * @throws ConnectionException
     */
    public static function bindUnix(
        string $socketFile,
        SocketServerOptions $options = new SocketServerOptions(),
    ): SocketServer {
        $options->setTransport(Transport::Unix);

        return self::bind(
            $socketFile,
            null,
            $options,
        );
    }
}
