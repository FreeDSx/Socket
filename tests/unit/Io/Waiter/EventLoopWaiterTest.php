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

namespace Tests\Unit\FreeDSx\Socket\Io\Waiter;

use FreeDSx\EventLoop\EventLoop;
use FreeDSx\Socket\Io\Waiter\EventLoopWaiter;
use PHPUnit\Framework\TestCase;

final class EventLoopWaiterTest extends TestCase
{
    public function test_a_pause_of_zero_goes_on_outside_of_a_task(): void
    {
        $this->expectNotToPerformAssertions();

        (new EventLoopWaiter(EventLoop::create()))->pause(0.0);
    }
}
