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
use FreeDSx\Socket\Io\Waiter\StreamWaiterInterface;
use FreeDSx\Socket\SocketOptionsInterface;
use FreeDSx\Socket\Timeout\Deadline;
use FreeDSx\Socket\Timeout\PollBackoff;
use FreeDSx\Socket\Transport;
use Socket;

use function extension_loaded;
use function is_array;
use function is_string;
use function socket_addrinfo_explain;
use function socket_addrinfo_lookup;
use function socket_connect;
use function socket_create;
use function socket_export_stream;
use function socket_getpeername;
use function socket_last_error;
use function socket_select;
use function socket_set_nonblock;
use function str_contains;
use function str_starts_with;
use function stream_context_get_options;
use function stream_context_set_option;
use function usort;

/**
 * Connects with a plain socket because PHP on Windows blocks for half a second to close a stream that never connected.
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
readonly class SocketConnector
{
    public function __construct(private StreamWaiterInterface $waiter)
    {
    }

    public static function isNeededFor(SocketOptionsInterface $options): bool
    {
        return PHP_OS_FAMILY === 'Windows'
            && extension_loaded('sockets')
            && $options->getTransport() === Transport::Tcp;
    }

    /**
     * @return list<string> Empty when the host is not known.
     */
    public static function addressesOf(string $host): array
    {
        // A lookup would drop the network interface that an IPv6 address can name.
        if (str_contains($host, ':')) {
            return [$host];
        }

        $found = @socket_addrinfo_lookup(
            $host,
            null,
            ['ai_socktype' => SOCK_STREAM],
        );
        $addresses = [];
        foreach ($found ?: [] as $info) {
            $address = socket_addrinfo_explain($info)['ai_addr'] ?? null;
            $ip = is_array($address)
                ? $address['sin6_addr'] ?? $address['sin_addr'] ?? null
                : null;
            if (is_string($ip)) {
                $addresses[] = $ip;
            }
        }
        // The lookup leaves out the network interface that a link-local address needs.
        usort(
            $addresses,
            static fn(
                string $a,
                string $b,
            ): int => self::isLinkLocal($a) <=> self::isLinkLocal($b),
        );

        return $addresses;
    }

    /**
     * @param resource $context
     * @return resource|null Null when the address refuses or does not answer in time.
     * @throws ConnectionException when it cannot wait.
     */
    public function connect(
        string $address,
        int $port,
        Deadline $deadline,
        $context,
    ) {
        $isIpv6 = str_contains(
            $address,
            ':',
        );
        $socket = @socket_create(
            $isIpv6 ? AF_INET6 : AF_INET,
            SOCK_STREAM,
            SOL_TCP,
        );
        if ($socket === false || !$this->isConnected($socket, $address, $port, $deadline)) {
            return null;
        }

        $stream = socket_export_stream($socket);
        if ($stream === false) {
            return null;
        }
        self::copyTlsOptions(
            $context,
            $stream,
        );

        return $stream;
    }

    /**
     * @param resource $context
     * @param resource $stream
     */
    private static function copyTlsOptions(
        $context,
        $stream,
    ): void {
        $options = stream_context_get_options($context)['ssl'] ?? null;
        if (!is_array($options)) {
            return;
        }

        foreach ($options as $name => $value) {
            stream_context_set_option(
                $stream,
                'ssl',
                (string) $name,
                $value,
            );
        }
    }

    /**
     * @throws ConnectionException
     */
    private function isConnected(
        Socket $socket,
        string $address,
        int $port,
        Deadline $deadline,
    ): bool {
        socket_set_nonblock($socket);
        $isStarted = @socket_connect(
            $socket,
            $address,
            $port,
        ) || socket_last_error($socket) === SOCKET_EWOULDBLOCK;
        if (!$isStarted) {
            return false;
        }

        $backoff = new PollBackoff();
        while (!self::isSettled($socket)) {
            if ($deadline->remaining() === 0.0) {
                return false;
            }
            $this->waiter->pause($backoff->next() / 1_000_000);
        }

        return @socket_getpeername(
            $socket,
            $peer,
        );
    }

    private static function isLinkLocal(string $address): bool
    {
        return str_starts_with(
            $address,
            'fe80:',
        );
    }

    private static function isSettled(Socket $socket): bool
    {
        $read = null;
        $write = [$socket];
        // Windows reports a refused connection only here.
        $except = [$socket];

        return @socket_select(
            $read,
            $write,
            $except,
            0,
        ) !== 0;
    }
}
