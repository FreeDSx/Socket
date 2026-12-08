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
        $held = [];
        while (count($held) < 1100 + self::HEADROOM) {
            $handle = @fopen(
                '/dev/null',
                'r',
            );
            if ($handle === false) {
                self::markTestSkipped('Not enough descriptors to pass what select can watch.');
            }
            $held[] = $handle;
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
