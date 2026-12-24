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
use FreeDSx\Socket\Exception\IdleTimeoutException;
use FreeDSx\Socket\Exception\ReadTimeoutException;
use FreeDSx\Socket\Io\ConnectionIoInterface;
use FreeDSx\Socket\Tls\Certificate;
use OpenSSLCertificate;

use function is_array;
use function is_string;
use function stream_context_create;
use function stream_context_get_options;
use function stream_socket_get_name;

/**
 * Represents a generic socket.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class Socket
{
    protected ?SocketAddress $peerAddress = null;

    /**
     * @var resource|null
     */
    protected $socket;

    /**
     * @var resource|null
     */
    protected $context;

    private ?ConnectionIoInterface $connection = null;

    /**
     * @param resource|null $resource
     */
    public function __construct(
        $resource = null,
        protected readonly SocketOptionsInterface $options = new SocketOptions(),
    ) {
        if ($resource !== null) {
            $this->attach($resource);
        }
    }

    /**
     * Waits for bytes, returning false once the peer has closed.
     *
     * @param float|null $timeout The most seconds the read may take when shorter than the read timeout.
     * @throws IdleTimeoutException when the read makes no progress within the configured read timeout.
     * @throws ReadTimeoutException when the read does not complete within the timeout given for it.
     */
    public function read(?float $timeout = null): string|false
    {
        return $this->getConnection()->read($timeout);
    }

    /**
     * Takes the bytes that are already here without waiting, or an empty string when there are none.
     */
    public function readAvailable(): string
    {
        return $this->getConnection()->readAvailable();
    }

    public function write(string $data): static
    {
        $this->getConnection()->write($data);

        return $this;
    }

    public function isConnected(): bool
    {
        if ($this->socket === null) {
            return false;
        }

        // Slight optimization. The feof() method should be more accurate and unix socket should be less likely.
        // In PHP 8.2 feof is not accurate for checking a UNIX socket.
        if ($this->options->getTransport() !== Transport::Unix) {
            return !@\feof($this->socket);
        }

        // The is_resource() function will also check if a resource is connected or not.
        return \is_resource($this->socket);
    }

    public function isEncrypted(): bool
    {
        return $this->connection?->isEncrypted() ?? false;
    }

    /**
     * The address of the other end, or null when it is not known (such as for a socket pair).
     */
    public function getPeerAddress(): ?SocketAddress
    {
        return $this->peerAddress;
    }

    /**
     * The peer's verified TLS certificate, if one was presented during the handshake.
     */
    public function getPeerCertificate(): ?Certificate
    {
        if ($this->socket === null) {
            return null;
        }

        $ssl = stream_context_get_options($this->socket)['ssl'] ?? null;
        $peer = is_array($ssl)
            ? ($ssl['peer_certificate'] ?? null)
            : null;

        return $peer instanceof OpenSSLCertificate
            ? Certificate::fromX509($peer)
            : null;
    }

    /**
     * @param bool $shutdown False closes only this process's FD copy without affecting shared socket state.
     */
    public function close(bool $shutdown = true): static
    {
        $this->connection?->close($shutdown);
        $this->connection = null;
        $this->socket = null;
        $this->context = null;

        return $this;
    }

    /**
     * Enable/Disable encryption on the TCP connection stream.
     *
     * @throws ConnectionException
     */
    public function encrypt(bool $encrypt): static
    {
        $this->getConnection()->encrypt($encrypt);

        return $this;
    }

    /**
     * @throws ConnectionException
     */
    public function connect(string $host): static
    {
        $this->attach($this->options->getIo()->connect(
            $host,
            $this->options,
            $this->createSocketContext(),
        ));

        return $this;
    }

    public function getOptions(): SocketOptionsInterface
    {
        return $this->options;
    }

    /**
     * Create a socket by connecting to a specific host.
     *
     * @throws ConnectionException
     */
    public static function create(
        string $host,
        SocketOptions $options = new SocketOptions(),
    ): Socket {
        return (new self(
            null,
            $options,
        ))->connect($host);
    }

    /**
     * Create a UNIX based socket.
     *
     * @param string $file The full path to the unix socket.
     * @throws ConnectionException
     */
    public static function unix(
        string $file,
        ?SocketOptions $options = null,
    ): Socket {
        $options ??= new SocketOptions();
        $options->setTransport(Transport::Unix);

        return self::create($file, $options);
    }

    /**
     * Create a TCP based socket.
     *
     * @throws ConnectionException
     */
    public static function tcp(
        string $host,
        SocketOptions $options = new SocketOptions(),
    ): Socket {
        $options->setTransport(Transport::Tcp);

        return self::create(
            $host,
            $options,
        );
    }

    /**
     * Create a UDP based socket.
     *
     * @throws ConnectionException
     */
    public static function udp(
        string $host,
        SocketOptions $options = new SocketOptions(),
    ): Socket {
        $options
            ->setTransport(Transport::Udp)
            ->setBufferSize(65507);

        return self::create(
            $host,
            $options,
        );
    }

    /**
     * @return resource
     */
    protected function createSocketContext()
    {
        $this->context = stream_context_create([
            'ssl' => $this->options->toStreamContextSslOptions(),
        ]);

        return $this->context;
    }

    /**
     * @param resource $stream
     */
    private function attach($stream): void
    {
        $this->socket = $stream;
        $this->peerAddress = $this->peerAddressOf($stream);
        $this->connection = $this->options->getIo()->attach(
            $stream,
            $this->options,
        );
    }

    /**
     * @throws ConnectionException
     */
    private function getConnection(): ConnectionIoInterface
    {
        return $this->connection ?? throw new ConnectionException('The socket is not connected.');
    }

    /**
     * Read once when the socket connects and kept after it closes.
     *
     * @param resource $stream
     */
    private function peerAddressOf($stream): ?SocketAddress
    {
        if ($this->options->getTransport() === Transport::Unix) {
            return SocketAddress::unix();
        }

        $name = @stream_socket_get_name(
            $stream,
            true,
        );

        return is_string($name)
            ? SocketAddress::tryFromName($name)
            : null;
    }
}
