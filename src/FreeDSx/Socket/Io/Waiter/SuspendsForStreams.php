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
use FiberError;
use FreeDSx\Socket\Exception\ConnectionException;

use function hrtime;
use function spl_object_id;
use function sprintf;

/**
 * Builds the waits of a stream waiter from the callbacks of an event loop.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
trait SuspendsForStreams
{
    private const TURN = 10_000_000;

    /**
     * @var array<int, array<int, StreamWait>>
     */
    private array $waits = [];

    private ?int $turnStart = null;

    /**
     * Calls back whenever there is something to read or the connection is lost, and never before this returns.
     *
     * @param resource $stream
     * @param Closure(): void $callback
     * @return Closure(): void Takes the callback back.
     */
    abstract protected function onReadable(
        $stream,
        Closure $callback,
    ): Closure;

    /**
     * Calls back whenever the stream takes data or the connection is lost, and never before this returns.
     *
     * @param resource $stream
     * @param Closure(): void $callback
     * @return Closure(): void Takes the callback back.
     */
    abstract protected function onWritable(
        $stream,
        Closure $callback,
    ): Closure;

    /**
     * Calls back once the seconds have passed, and never before this returns.
     *
     * @param Closure(): void $callback
     * @return Closure(): void Takes the callback back.
     */
    abstract protected function onElapsed(
        float $seconds,
        Closure $callback,
    ): Closure;

    /**
     * Suspends the current fiber until the closure that the start receives is called, and returns what it was called with.
     *
     * @param Closure(Closure(bool): void): void $start
     */
    abstract protected function suspend(Closure $start): bool;

    public function awaitReadable(
        $stream,
        ?float $timeout,
    ): bool {
        return $this->awaitStream(
            $stream,
            $timeout,
            $this->onReadable(...),
        );
    }

    public function awaitWritable(
        $stream,
        ?float $timeout,
    ): bool {
        return $this->awaitStream(
            $stream,
            $timeout,
            $this->onWritable(...),
        );
    }

    public function release($stream): void
    {
        foreach ($this->waits[(int) $stream] ?? [] as $wait) {
            $wait->cancelCallbacks();
            // The caller closes the stream before the task goes on.
            $wait->addCancel($this->onElapsed(
                0.0,
                static fn() => $wait->end(false),
            ));
        }
    }

    public function pause(float $seconds): void
    {
        $wait = new StreamWait();

        try {
            $this->awaitEnd(
                $wait,
                fn() => $wait->addCancel($this->onElapsed(
                    $seconds,
                    static fn() => $wait->end(true),
                )),
            );
        } catch (FiberError $e) {
            // A signal handler cannot wait, but it can go on without letting others run.
            if ($seconds > 0.0) {
                self::throwUnableToWait($e);
            }
        }
    }

    public function isTurnOver(): bool
    {
        $now = hrtime(true);
        $this->turnStart ??= $now;

        return $now - $this->turnStart >= self::TURN;
    }

    /**
     * @param resource $stream
     * @param Closure(resource, Closure(): void): (Closure(): void) $watch
     */
    private function awaitStream(
        $stream,
        ?float $timeout,
        Closure $watch,
    ): bool {
        $wait = new StreamWait();
        $streamId = (int) $stream;
        $waitId = spl_object_id($wait);
        $this->waits[$streamId][$waitId] = $wait;

        try {
            return $this->awaitEnd(
                $wait,
                function () use ($wait, $stream, $timeout, $watch): void {
                    $wait->addCancel($watch(
                        $stream,
                        static fn() => $wait->end(true),
                    ));
                    if ($timeout !== null) {
                        $this->endAfter(
                            $timeout,
                            $wait,
                        );
                    }
                },
            );
        } catch (FiberError $e) {
            self::throwUnableToWait($e);
        } finally {
            unset($this->waits[$streamId][$waitId]);
            if ($this->waits[$streamId] === []) {
                unset($this->waits[$streamId]);
            }
        }
    }

    private function endAfter(
        float $seconds,
        StreamWait $wait,
    ): void {
        $end = static fn() => $wait->end(false);
        // A loop can run its timers before it notices what arrived in time.
        $checkOnceMore = fn() => $wait->addCancel($this->onElapsed(
            0.0,
            $end,
        ));

        $wait->addCancel($this->onElapsed(
            $seconds,
            $checkOnceMore,
        ));
    }

    /**
     * @throws ConnectionException
     */
    private static function throwUnableToWait(FiberError $e): never
    {
        throw new ConnectionException(
            sprintf(
                'Unable to wait on the socket. %s',
                $e->getMessage(),
            ),
            previous: $e,
        );
    }

    /**
     * @param Closure(): void $addCallbacks
     */
    private function awaitEnd(
        StreamWait $wait,
        Closure $addCallbacks,
    ): bool {
        try {
            return $this->suspend(static function (Closure $resume) use ($wait, $addCallbacks): void {
                $wait->start($resume);
                $addCallbacks();
            });
        } finally {
            // The fiber can also go on because something else threw into it.
            $wait->cancelCallbacks();
            $this->turnStart = hrtime(true);
        }
    }
}
