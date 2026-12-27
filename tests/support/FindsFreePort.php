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

namespace Tests\Support\FreeDSx\Socket;

use FreeDSx\Socket\Transport;

trait FindsFreePort
{
    /**
     * Windows can block a port for one transport only.
     */
    private static function freePort(Transport $transport = Transport::Tcp): int
    {
        $probe = stream_socket_server(
            $transport->value . '://127.0.0.1:0',
            flags: $transport === Transport::Udp
                ? STREAM_SERVER_BIND
                : STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
        );
        if ($probe === false) {
            self::fail('Unable to find a free port.');
        }
        $name = stream_socket_get_name(
            $probe,
            false,
        );
        fclose($probe);
        if ($name === false) {
            self::fail('Unable to read the free port.');
        }

        return (int) substr(
            $name,
            (int) strrpos(
                $name,
                ':',
            ) + 1,
        );
    }
}
