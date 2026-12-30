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

namespace Tests\Support\FreeDSx\Socket\EventLoop;

use Closure;
use FreeDSx\EventLoop\EventLoop;
use FreeDSx\EventLoop\Poller\PollerType;
use FreeDSx\EventLoop\TaskGroup;
use FreeDSx\Socket\Io\EventLoopIo;
use FreeDSx\Socket\Io\Waiter\EventLoopWaiter;
use FreeDSx\Socket\SocketOptions;
use FreeDSx\Socket\SocketServerOptions;

trait RunsOnEventLoop
{
    private const WAIT_SECONDS = 5;

    private const TEST_SECONDS = 15;

    private EventLoop $loop;

    /**
     * @return array<string, array{PollerType}>
     */
    public static function pollerProvider(): array
    {
        $pollers = ['Select' => [PollerType::Select]];
        if (PHP_VERSION_ID >= 80600) {
            $pollers['Native'] = [PollerType::Native];
        }

        return $pollers;
    }

    private function useLoop(PollerType $poller): void
    {
        $this->loop = EventLoop::create($poller);
    }

    /**
     * Fails instead of hanging when the test does not end.
     */
    private function runInLoop(Closure $main): void
    {
        $this->loop->run(function () use ($main): void {
            $test = new TaskGroup($this->loop);
            $test->spawn($main);

            self::assertTrue(
                $test->wait(self::TEST_SECONDS),
                'The test did not end in time.',
            );
        });
    }

    /**
     * Gives up after a second.
     */
    private function useUpTurn(): void
    {
        $started = hrtime(true);
        while (!$this->loop->isTurnOver() && hrtime(true) - $started < 1_000_000_000) {
            continue;
        }
    }

    /**
     * Counts how often another task runs during this call.
     */
    private function countTurnsDuring(Closure $call): int
    {
        $calls = new TaskGroup($this->loop);
        $calls->spawn($call);

        $turns = 0;
        while (!$calls->wait(0.0)) {
            $turns++;
        }

        return $turns;
    }

    /**
     * Counts how often another task runs during five of these calls with a whole turn between them.
     */
    private function countTurnsBetween(Closure $call): int
    {
        return $this->countTurnsDuring(function () use ($call): void {
            for ($i = 0; $i < 5; $i++) {
                $call();
                $this->useUpTurn();
            }
        });
    }

    private function io(): EventLoopIo
    {
        return new EventLoopIo(new EventLoopWaiter($this->loop));
    }

    private function serverOptions(): SocketServerOptions
    {
        return (new SocketServerOptions())
            ->setIo($this->io())
            ->setIdleTimeout(self::WAIT_SECONDS);
    }

    private function clientOptions(): SocketOptions
    {
        return (new SocketOptions())
            ->setStreamWaiter(new EventLoopWaiter($this->loop))
            ->setTimeoutConnect(self::WAIT_SECONDS)
            ->setTimeoutRead(self::WAIT_SECONDS)
            ->setSslValidateCert(false);
    }
}
