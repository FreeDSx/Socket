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

trait HoldsDescriptorsPastSelect
{
    private const HEADROOM = 8;

    /**
     * Holds open enough descriptors that the next one opened is past what select can watch, with room left for more.
     *
     * @return list<resource>
     */
    private function holdDescriptorsPastSelect(): array
    {
        $wanted = 1100 + self::HEADROOM;
        $held = [];
        // The test runner's own handler may need a class file it cannot open while no descriptor is free.
        set_error_handler(static fn (): bool => true);
        while (count($held) < $wanted) {
            $handle = @fopen(
                '/dev/null',
                'r',
            );
            if ($handle === false) {
                break;
            }
            $held[] = $handle;
        }
        restore_error_handler();

        if (count($held) < $wanted) {
            $this->releaseDescriptors($held);
            self::markTestSkipped('Not enough descriptors to pass what select can watch.');
        }
        $this->releaseDescriptors(array_splice(
            $held,
            -self::HEADROOM,
        ));

        return $held;
    }

    /**
     * @param list<resource> $held
     */
    private function releaseDescriptors(array $held): void
    {
        foreach ($held as $handle) {
            fclose($handle);
        }
    }
}
