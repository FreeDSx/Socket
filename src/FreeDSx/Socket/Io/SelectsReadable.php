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

use function fmod;

/**
 * Waits on a single stream with a select.
 *
 * Functions that wait are left unimported, since the JIT can bind an imported one before something else may hook it (such as Swoole).
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
trait SelectsReadable
{
    /**
     * Waits up to the timeout in seconds, or without limit when null, for the stream to become readable.
     *
     * @param resource $stream
     */
    private static function selectReadable(
        $stream,
        ?float $timeout,
    ): int|false {
        $read = [$stream];
        $write = [];
        $except = [];
        $fraction = $timeout === null
            ? 0.0
            : fmod(
                $timeout,
                1.0,
            );

        return @stream_select(
            $read,
            $write,
            $except,
            $timeout === null
                ? null
                : (int) $timeout,
            (int) ($fraction * 1_000_000),
        );
    }
}
