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

use Fiber;
use FreeDSx\Socket\Exception\ConnectionException;
use PHPUnit\Framework\TestCase;
use Tests\Support\FreeDSx\Socket\EventLoop\ManualWaiter;

final class SuspendsForStreamsTest extends TestCase
{
    private ManualWaiter $subject;

    /**
     * @var resource
     */
    private $stream;

    protected function setUp(): void
    {
        $stream = fopen(
            'php://memory',
            'r+',
        );
        self::assertNotFalse($stream);
        $this->stream = $stream;
        $this->subject = new ManualWaiter();
    }

    public function test_a_wait_takes_back_its_stream_once_the_timeout_passes(): void
    {
        $fiber = $this->startWaiting(5.0);

        $this->subject->callTimerCallbacks();
        $this->subject->callTimerCallbacks();

        self::assertFalse($fiber->getReturn());
        self::assertSame(
            0,
            $this->subject->countStreamCallbacks(),
        );
    }

    public function test_a_stream_that_is_ready_as_the_timeout_passes_still_counts(): void
    {
        $fiber = $this->startWaiting(5.0);

        $this->subject->callTimerCallbacks();
        $this->subject->callStreamCallbacks();

        self::assertTrue($fiber->getReturn());
        self::assertSame(
            0,
            $this->subject->countTimerCallbacks(),
        );
    }

    public function test_a_wait_throws_where_the_fiber_cannot_be_suspended(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Unable to wait on the socket.');

        $this->subject->awaitReadable(
            $this->stream,
            5.0,
        );
    }

    public function test_a_pause_of_zero_goes_on_where_the_fiber_cannot_be_suspended(): void
    {
        $this->subject->pause(0.0);

        self::assertSame(
            0,
            $this->subject->countTimerCallbacks(),
        );
    }

    public function test_a_turn_ends_without_a_wait(): void
    {
        $this->subject->isTurnOver();
        $started = hrtime(true);
        // A sleep on Windows can end early.
        while (hrtime(true) - $started < 10_000_000) {
            usleep(1_000);
        }

        self::assertTrue($this->subject->isTurnOver());
    }

    public function test_a_released_wait_goes_on_only_after_the_stream_can_be_closed(): void
    {
        $fiber = $this->startWaiting(5.0);

        $this->subject->release($this->stream);

        self::assertTrue($fiber->isSuspended());
        self::assertSame(
            0,
            $this->subject->countStreamCallbacks(),
        );

        $this->subject->callTimerCallbacks();

        self::assertFalse($fiber->getReturn());
    }

    public function test_releasing_a_stream_without_a_wait_does_nothing(): void
    {
        $this->startWaiting(5.0);
        $this->subject->callStreamCallbacks();

        $this->subject->release($this->stream);

        self::assertSame(
            0,
            $this->subject->countTimerCallbacks(),
        );
    }

    public function test_a_pause_that_something_else_ends_takes_back_its_timer(): void
    {
        $fiber = new Fiber(fn() => $this->subject->pause(0.0));
        $fiber->start();

        try {
            $fiber->throw(new ConnectionException('cancelled'));
            self::fail('The exception did not leave the pause.');
        } catch (ConnectionException) {
            self::assertSame(
                0,
                $this->subject->countTimerCallbacks(),
            );
        }
    }

    /**
     * @return Fiber<mixed, mixed, mixed, mixed>
     */
    private function startWaiting(?float $timeout): Fiber
    {
        $fiber = new Fiber(fn(): bool => $this->subject->awaitReadable(
            $this->stream,
            $timeout,
        ));
        $fiber->start();

        return $fiber;
    }
}
