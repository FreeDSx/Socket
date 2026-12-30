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
use Fiber;
use FreeDSx\Socket\Io\Waiter\StreamWaiterInterface;
use FreeDSx\Socket\Io\Waiter\SuspendsForStreams;

/**
 * Calls back only when the test asks for it.
 */
final class ManualWaiter implements StreamWaiterInterface
{
    use SuspendsForStreams;

    /**
     * @var array<int, Closure(): void>
     */
    private array $streamCallbacks = [];

    /**
     * @var array<int, Closure(): void>
     */
    private array $timerCallbacks = [];

    private int $lastCallback = 0;

    public function countStreamCallbacks(): int
    {
        return count($this->streamCallbacks);
    }

    public function countTimerCallbacks(): int
    {
        return count($this->timerCallbacks);
    }

    public function callStreamCallbacks(): void
    {
        foreach ($this->streamCallbacks as $callback) {
            $callback();
        }
    }

    public function callTimerCallbacks(): void
    {
        foreach ($this->timerCallbacks as $id => $callback) {
            unset($this->timerCallbacks[$id]);
            $callback();
        }
    }

    protected function onReadable(
        $stream,
        Closure $callback,
    ): Closure {
        $id = ++$this->lastCallback;
        $this->streamCallbacks[$id] = $callback;

        return function () use ($id): void {
            unset($this->streamCallbacks[$id]);
        };
    }

    protected function onWritable(
        $stream,
        Closure $callback,
    ): Closure {
        return $this->onReadable(
            $stream,
            $callback,
        );
    }

    protected function onElapsed(
        float $seconds,
        Closure $callback,
    ): Closure {
        $id = ++$this->lastCallback;
        $this->timerCallbacks[$id] = $callback;

        return function () use ($id): void {
            unset($this->timerCallbacks[$id]);
        };
    }

    protected function suspend(Closure $start): bool
    {
        $fiber = Fiber::getCurrent();
        $start(static function (bool $isReady) use ($fiber): void {
            $fiber?->resume($isReady);
        });

        return Fiber::suspend() === true;
    }
}
