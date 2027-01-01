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

use FreeDSx\Socket\Exception\ConnectionException;
use function class_exists;

/**
 * TCP/UNIX socket server to accept client connections.
 */
class SocketServer implements SocketServerInterface
{
    private ?Listener $listener = null;

    public function __construct(private readonly SocketServerOptions $options = new SocketServerOptions())
    {
    }

    public function getOptions(): SocketServerOptions
    {
        return $this->options;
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
        if ($this->options->getTransport() === Transport::Udp) {
            throw new ConnectionException('A socket server cannot accept clients over UDP.');
        }

        return $this->serve(Listener::bind(
            $ip,
            $port,
            $this->options,
        ));
    }

    /**
     * Lets another process on Windows open this listener for as long as the returned object is kept.
     *
     * @throws ConnectionException
     */
    public function shareWith(int $processId): SharedSocket
    {
        return $this->listener?->shareWith($processId)
            ?? throw new ConnectionException('Only a server that listens can be shared.');
    }

    public function awaitClient(float $timeout = -1.0): bool
    {
        return $this->listener?->awaitClient($timeout) ?? false;
    }

    public function accept(float $timeout = -1.0): ?Socket
    {
        $accepted = $this->listener?->accept($timeout);

        if ($accepted === null) {
            return null;
        }

        return new Socket(
            $accepted,
            self::optionsForAcceptedClient($this->options),
        );
    }

    public function close(bool $shutdown = true): static
    {
        $this->listener?->close($shutdown);
        $this->listener = null;

        return $this;
    }

    private function serve(Listener $listener): static
    {
        $this->listener = $listener;
        // An accepted client may take the last descriptor, leaving none to load this with.
        class_exists(SocketAddress::class);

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
     * Create the socket server. Binds and listens on a specific port.
     *
     * @throws ConnectionException
     */
    public static function bind(
        string $ip,
        ?int $port,
        SocketServerOptions $options = new SocketServerOptions(),
    ): SocketServer {
        return (new self($options))->listen(
            $ip,
            $port,
        );
    }

    /**
     * Create a server from a listener another process shared; only one process may accept from it at a time.
     *
     * @throws ConnectionException
     */
    public static function fromShared(
        string $id,
        SocketServerOptions $options = new SocketServerOptions(),
    ): SocketServer {
        return (new self($options))->serve(Listener::openShared(
            $id,
            $options,
        ));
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
