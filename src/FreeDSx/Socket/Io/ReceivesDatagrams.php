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

use FreeDSx\Socket\Datagram\Datagram;
use FreeDSx\Socket\SocketAddress;

use function is_string;
use function stream_socket_recvfrom;

/**
 * Takes a waiting datagram off a listener.
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
trait ReceivesDatagrams
{
    /**
     * Returns null when the datagram that was waiting is gone, such as to another process.
     *
     * @param resource $listener
     * @param positive-int $length
     */
    private static function receiveDatagram(
        $listener,
        int $length,
    ): ?Datagram {
        $sender = null;
        $data = stream_socket_recvfrom(
            $listener,
            $length,
            0,
            $sender,
        );
        if ($data === false) {
            return null;
        }

        return new Datagram(
            $data,
            is_string($sender)
                ? SocketAddress::tryFromName($sender)
                : null,
        );
    }
}
