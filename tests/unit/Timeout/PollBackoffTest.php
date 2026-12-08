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

namespace Tests\Unit\FreeDSx\Socket\Timeout;

use FreeDSx\Socket\Timeout\PollBackoff;
use PHPUnit\Framework\TestCase;

final class PollBackoffTest extends TestCase
{
    public function test_it_doubles_the_pause_up_to_a_millisecond(): void
    {
        $subject = new PollBackoff();

        self::assertSame(
            [
                50,
                100,
                200,
                400,
                800,
                1_000,
                1_000,
            ],
            array_map(
                static fn(): int => $subject->next(),
                range(
                    1,
                    7,
                ),
            ),
        );
    }

    public function test_a_reset_starts_the_pause_over(): void
    {
        $subject = new PollBackoff();
        $subject->next();
        $subject->next();

        $subject->reset();

        self::assertSame(
            50,
            $subject->next(),
        );
    }
}
