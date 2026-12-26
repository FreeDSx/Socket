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

trait BoundsRunawaySpins
{
    /**
     * Ends a test in its own process that spins, by its time or by the warnings the spin piles up, instead of hanging.
     */
    private function boundARunawaySpin(): void
    {
        set_time_limit(10);
        ini_set(
            'memory_limit',
            '256M',
        );
    }
}
