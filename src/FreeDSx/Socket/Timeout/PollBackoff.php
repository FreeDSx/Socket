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

namespace FreeDSx\Socket\Timeout;

use function min;

/**
 * The pause between polls that find nothing, doubling from 50 microseconds up to a millisecond.
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class PollBackoff
{
    private const FIRST_MICROSECONDS = 50;

    private const LAST_MICROSECONDS = 1_000;

    private int $microseconds = self::FIRST_MICROSECONDS;

    /**
     * The microseconds to pause before the next poll, longer each time up to the last.
     */
    public function next(): int
    {
        $pause = $this->microseconds;
        $this->microseconds = min(
            $this->microseconds * 2,
            self::LAST_MICROSECONDS,
        );

        return $pause;
    }

    public function reset(): void
    {
        $this->microseconds = self::FIRST_MICROSECONDS;
    }
}
