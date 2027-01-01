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
use Socket as PhpSocket;

use function extension_loaded;
use function filter_var;
use function socket_bind;
use function socket_create;
use function socket_export_stream;
use function socket_last_error;
use function socket_listen;
use function socket_set_option;
use function socket_strerror;
use function sprintf;
use function str_contains;
use function trim;
use function version_compare;

/**
 * A TCP port that no other server on Windows can open, for PHP versions before 8.6.
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class ExclusivePort
{
    /**
     * Windows defines SO_EXCLUSIVEADDRUSE like this, and PHP only has a constant for it since 8.4.
     */
    private const EXCLUSIVE = ~SO_REUSEADDR;

    public static function isNeeded(
        string $ip,
        SocketServerOptions $options,
    ): bool {
        $isOldPhp = version_compare(
            PHP_VERSION,
            '8.6.0',
            '<',
        );
        $isIp = filter_var(
            self::withoutBrackets($ip),
            FILTER_VALIDATE_IP,
        ) !== false;

        return $isOldPhp
            && $isIp
            && extension_loaded('sockets')
            && !$options->isUseSsl();
    }

    /**
     * @return resource
     * @throws ConnectionException
     */
    public static function listen(
        string $ip,
        int $port,
        ?int $backlog,
    ) {
        $ip = self::withoutBrackets($ip);
        $socket = @socket_create(
            str_contains($ip, ':') ? AF_INET6 : AF_INET,
            SOCK_STREAM,
            SOL_TCP,
        );
        if ($socket === false) {
            self::throwLastError();
        }

        $isListening = @socket_set_option(
            $socket,
            SOL_SOCKET,
            self::EXCLUSIVE,
            1,
        ) && @socket_bind(
            $socket,
            $ip,
            $port,
        ) && @socket_listen(
            $socket,
            $backlog ?? SOMAXCONN,
        );
        $stream = $isListening
            ? @socket_export_stream($socket)
            : false;

        return $stream === false
            ? self::throwLastError($socket)
            : $stream;
    }

    /**
     * @throws ConnectionException
     */
    private static function throwLastError(?PhpSocket $socket = null): never
    {
        $error = socket_last_error($socket);

        throw new ConnectionException(sprintf(
            'Unable to open TCP socket (%s): %s',
            $error,
            trim(socket_strerror($error)),
        ));
    }

    private static function withoutBrackets(string $ip): string
    {
        return trim(
            $ip,
            '[]',
        );
    }
}
