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

namespace Tests\Support\FreeDSx\Socket\Limits;

trait FillsSendBuffer
{
    private const MOST_WRITES = 10_000;

    /**
     * Sends until there is no more room and returns the number of bytes sent.
     *
     * @param resource $stream A stream that does not block.
     */
    private static function fillSendBuffer($stream): int
    {
        $data = str_repeat(
            'x',
            65_536,
        );
        $sent = 0;
        for ($i = 0; $i < self::MOST_WRITES; $i++) {
            if (!self::hasRoomToSend($stream)) {
                return $sent;
            }
            $sent += (int) fwrite(
                $stream,
                $data,
            );
        }

        self::fail('The stream always has room to send.');
    }

    /**
     * @param resource $stream
     */
    private static function hasRoomToSend($stream): bool
    {
        $read = null;
        $write = [$stream];
        $except = null;

        return stream_select(
            $read,
            $write,
            $except,
            0,
            20_000,
        ) === 1;
    }
}
