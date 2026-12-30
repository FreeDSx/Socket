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
use FreeDSx\Socket\Io\Waiter\RevoltWaiter;
use FreeDSx\Socket\Io\Waiter\StreamWaiterInterface;
use Revolt\EventLoop;
use Throwable;

final readonly class RevoltRunner implements LoopRunnerInterface
{
    private RevoltWaiter $waiter;

    public function __construct()
    {
        $this->waiter = new RevoltWaiter();
    }

    public function getWaiter(): StreamWaiterInterface
    {
        return $this->waiter;
    }

    public function run(Closure $main): void
    {
        $this->runUntilIdle(static function () use ($main): void {
            try {
                $main();
            } finally {
                EventLoop::getDriver()->stop();
            }
        });
    }

    public function runUntilIdle(Closure $main): void
    {
        $failures = [];
        EventLoop::queue(static function () use ($main, &$failures): void {
            try {
                $main();
            } catch (Throwable $e) {
                $failures[] = $e;
            }
        });
        EventLoop::run();

        foreach ($failures as $failure) {
            throw $failure;
        }
    }

    public function spawn(Closure $task): void
    {
        EventLoop::queue($task);
    }
}
