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

namespace FreeDSx\Socket\Io\Waiter;

use Closure;
use FreeDSx\Socket\Exception\WaitCancelledException;
use React\EventLoop\Loop;
use React\Promise\Promise;

use function React\Async\await;

/**
 * Waits on the event loop of ReactPHP.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
final class ReactWaiter implements StreamWaiterInterface
{
    use SuspendsForStreams;

    protected function onReadable(
        $stream,
        Closure $callback,
    ): Closure {
        Loop::addReadStream(
            $stream,
            $callback,
        );

        return static fn() => Loop::removeReadStream($stream);
    }

    protected function onWritable(
        $stream,
        Closure $callback,
    ): Closure {
        Loop::addWriteStream(
            $stream,
            $callback,
        );

        return static fn() => Loop::removeWriteStream($stream);
    }

    protected function onElapsed(
        float $seconds,
        Closure $callback,
    ): Closure {
        $timer = Loop::addTimer(
            $seconds,
            $callback,
        );

        return static fn() => Loop::cancelTimer($timer);
    }

    protected function suspend(Closure $start): bool
    {
        return true === await(new Promise(
            static fn(callable $resolve) => $start($resolve(...)),
            static fn() => throw new WaitCancelledException('The wait on the socket was cancelled.'),
        ));
    }
}
