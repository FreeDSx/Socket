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

trait ExhaustsDescriptors
{
    private const SPARE_DESCRIPTORS = 8;

    private function requireDescriptorLimits(): void
    {
        if (!extension_loaded('posix')) {
            self::markTestSkipped('The posix extension is required to lower the descriptor limit.');
        }
    }

    /**
     * Runs the callback with only the given number of descriptors free, by lowering the limit and holding the rest.
     */
    private function withoutFreeDescriptors(
        callable $callback,
        int $free = 0,
    ): mixed {
        $limits = posix_getrlimit();
        $soft = self::limitOf($limits['soft openfiles'] ?? 'unlimited');
        $hard = self::limitOf($limits['hard openfiles'] ?? 'unlimited');
        $lowered = posix_setrlimit(
            POSIX_RLIMIT_NOFILE,
            count((array) scandir('/dev/fd')) + self::SPARE_DESCRIPTORS,
            $hard,
        );
        if (!$lowered) {
            self::markTestSkipped('The descriptor limit could not be lowered.');
        }

        // The test runner's own handler may need a class file it cannot open while no descriptor is free.
        set_error_handler(static fn (): bool => true);
        $held = [];
        try {
            while (count($held) < self::SPARE_DESCRIPTORS * 4) {
                $handle = @fopen(
                    '/dev/null',
                    'r',
                );
                if ($handle === false) {
                    break;
                }
                $held[] = $handle;
            }
            self::closeAll(array_splice(
                $held,
                0,
                $free,
            ));

            return $callback();
        } finally {
            self::closeAll($held);
            restore_error_handler();
            $restored = posix_setrlimit(
                POSIX_RLIMIT_NOFILE,
                $soft,
                $hard,
            );
            if (!$restored) {
                self::fail('The descriptor limit could not be restored.');
            }
        }
    }

    /**
     * @param list<resource> $handles
     */
    private static function closeAll(array $handles): void
    {
        foreach ($handles as $handle) {
            fclose($handle);
        }
    }

    private static function limitOf(int|string $limit): int
    {
        return $limit === 'unlimited'
            ? POSIX_RLIMIT_INFINITY
            : (int) $limit;
    }
}
