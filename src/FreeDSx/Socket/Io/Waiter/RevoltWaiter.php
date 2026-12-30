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
use Revolt\EventLoop;

/**
 * Waits on the Revolt event loop that Amp uses.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
final class RevoltWaiter implements StreamWaiterInterface
{
    use SuspendsForStreams;

    protected function onReadable(
        $stream,
        Closure $callback,
    ): Closure {
        $id = EventLoop::onReadable(
            $stream,
            $callback,
        );

        return static fn() => EventLoop::cancel($id);
    }

    protected function onWritable(
        $stream,
        Closure $callback,
    ): Closure {
        $id = EventLoop::onWritable(
            $stream,
            $callback,
        );

        return static fn() => EventLoop::cancel($id);
    }

    protected function onElapsed(
        float $seconds,
        Closure $callback,
    ): Closure {
        $id = EventLoop::delay(
            $seconds,
            $callback,
        );

        return static fn() => EventLoop::cancel($id);
    }

    protected function suspend(Closure $start): bool
    {
        $suspension = EventLoop::getSuspension();
        $start($suspension->resume(...));

        return $suspension->suspend() === true;
    }
}
