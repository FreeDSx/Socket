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

namespace Tests\Support\FreeDSx\Socket\EventLoop\Runner;

use Closure;
use FreeDSx\Socket\Io\Waiter\StreamWaiterInterface;
use Throwable;

/**
 * Runs the tasks of a test on one of the event loops that a client can use.
 */
interface LoopRunnerInterface
{
    public function getWaiter(): StreamWaiterInterface;

    /**
     * Stops the loop when the main task ends and throws what it threw.
     *
     * @throws Throwable
     */
    public function run(Closure $main): void;

    /**
     * Runs the loop for as long as anything is left in it to wait for, and throws what the main task threw.
     *
     * @throws Throwable
     */
    public function runUntilIdle(Closure $main): void;

    public function spawn(Closure $task): void;
}
