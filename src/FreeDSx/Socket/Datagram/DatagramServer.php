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

namespace FreeDSx\Socket\Datagram;

use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Listener;
use FreeDSx\Socket\SocketAddress;
use FreeDSx\Socket\SocketServerOptions;
use FreeDSx\Socket\Transport;
use function class_exists;

/**
 * UDP server to receive datagrams.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
final class DatagramServer implements DatagramServerInterface
{
    /**
     * The most data a UDP packet can carry over IPv6, which is more than IPv4 allows.
     */
    private const MAX_LENGTH = 65527;

    private function __construct(private ?Listener $listener)
    {
    }

    /**
     * @throws ConnectionException
     */
    public static function bind(
        string $ip,
        int $port,
        SocketServerOptions $options = new SocketServerOptions(),
    ): self {
        $options->setTransport(Transport::Udp);
        $listener = Listener::bind(
            $ip,
            $port,
            $options,
        );
        // A datagram may arrive with no descriptor left to load these with.
        class_exists(Datagram::class);
        class_exists(SocketAddress::class);

        return new self($listener);
    }

    public function receive(float $timeout = -1.0): ?Datagram
    {
        if ($this->listener === null) {
            throw new ConnectionException('The server is closed.');
        }

        return $this->listener->receive(
            $timeout,
            self::MAX_LENGTH,
        );
    }

    public function close(bool $shutdown = true): static
    {
        $this->listener?->close($shutdown);
        $this->listener = null;

        return $this;
    }
}
