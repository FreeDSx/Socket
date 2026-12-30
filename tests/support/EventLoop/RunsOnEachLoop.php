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
use FreeDSx\Socket\SocketOptions;
use SplQueue;
use Tests\Support\FreeDSx\Socket\EventLoop\Runner\LoopRunnerInterface;
use Tests\Support\FreeDSx\Socket\EventLoop\Runner\ReactRunner;
use Tests\Support\FreeDSx\Socket\EventLoop\Runner\RevoltRunner;
use Throwable;

trait RunsOnEachLoop
{
    private const WAIT_SECONDS = 5;

    private const TEST_SECONDS = 15;

    private LoopRunnerInterface $runner;

    /**
     * @return array<string, array{LoopRunnerInterface}>
     */
    public static function runnerProvider(): array
    {
        return [
            'ReactPHP' => [new ReactRunner()],
            'Revolt' => [new RevoltRunner()],
        ];
    }

    private function useRunner(LoopRunnerInterface $runner): void
    {
        $this->runner = $runner;
    }

    /**
     * Fails instead of hanging when the test does not end.
     */
    private function runInLoop(Closure $test): void
    {
        $this->runner->run(function () use ($test): void {
            $this->awaitTest($test);
        });
    }

    private function awaitTest(Closure $test): void
    {
        /** @var SplQueue<?Throwable> $results */
        $results = new SplQueue();
        $this->runner->spawn(static function () use ($test, $results): void {
            try {
                $test();
                $results->enqueue(null);
            } catch (Throwable $e) {
                $results->enqueue($e);
            }
        });
        $this->awaitCount(
            1,
            $results,
        );

        $failure = $results->dequeue();
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param SplQueue<covariant mixed> $results
     */
    private function awaitCount(
        int $count,
        SplQueue $results,
    ): void {
        $started = hrtime(true);
        while (count($results) < $count && hrtime(true) - $started < self::TEST_SECONDS * 1_000_000_000) {
            $this->runner->getWaiter()->pause(0.001);
        }

        self::assertGreaterThanOrEqual(
            $count,
            count($results),
            'The tasks did not end in time.',
        );
    }

    private function clientOptions(): SocketOptions
    {
        return (new SocketOptions())
            ->setStreamWaiter($this->runner->getWaiter())
            ->setTimeoutConnect(self::WAIT_SECONDS)
            ->setTimeoutRead(self::WAIT_SECONDS)
            ->setSslValidateCert(false);
    }
}
