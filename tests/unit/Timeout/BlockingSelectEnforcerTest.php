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

namespace Tests\Unit\FreeDSx\Socket\Timeout;

use FreeDSx\Socket\Exception\WriteTimeoutException;
use FreeDSx\Socket\Timeout\BlockingSelectEnforcer;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\FreeDSx\Socket\Limits\BoundsRunawaySpins;
use Tests\Support\FreeDSx\Socket\Limits\HoldsDescriptorsPastSelect;
use Tests\Support\FreeDSx\Socket\Platform\RequiresNonWindows;

final class BlockingSelectEnforcerTest extends TestCase
{
    use BoundsRunawaySpins;
    use HoldsDescriptorsPastSelect;
    use RequiresNonWindows;

    private BlockingSelectEnforcer $subject;

    /**
     * @var resource|null
     */
    private $local;

    /**
     * @var resource|null
     */
    private $remote;

    protected function setUp(): void
    {
        $this->subject = new BlockingSelectEnforcer();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->remote)) {
            fclose($this->remote);
        }
        if (is_resource($this->local)) {
            fclose($this->local);
        }
    }

    public function test_it_sends_all_data_when_the_peer_reads(): void
    {
        [$local, $remote] = $this->createSocketPair();

        $this->subject->write(
            $local,
            '0123456789',
            5,
        );

        self::assertSame(
            '0123456789',
            fread($remote, 10),
        );
    }

    public function test_it_restores_blocking_mode_after_a_successful_write(): void
    {
        [$local] = $this->createSocketPair();

        $this->subject->write(
            $local,
            '0123456789',
            5,
        );

        self::assertTrue(stream_get_meta_data($local)['blocked']);
    }

    public function test_it_throws_when_the_peer_stops_reading(): void
    {
        $this->requireFillableSocket();

        [$local] = $this->createSocketPair();

        $this->expectException(WriteTimeoutException::class);

        $this->subject->write(
            $local,
            str_repeat('x', 32 * 1024 * 1024),
            1,
        );
    }

    public function test_a_signal_arriving_while_it_waits_does_not_abort_the_send(): void
    {
        $this->requireFillableSocket();

        if (!function_exists('pcntl_async_signals')) {
            self::markTestSkipped('The pcntl extension is required to interrupt the wait.');
        }

        self::assertStringEndsWith(
            'payload',
            $this->sendAfterASignalDrainsTheSocket(),
        );
    }

    #[RunInSeparateProcess]
    public function test_it_throws_when_the_peer_stops_reading_past_what_select_can_watch(): void
    {
        $this->requireFillableSocket();
        $this->boundARunawaySpin();
        $held = $this->holdDescriptorsPastSelect();
        [$local] = $this->createSocketPair();

        $this->expectException(WriteTimeoutException::class);

        try {
            $this->subject->write(
                $local,
                str_repeat(
                    'x',
                    32 * 1024 * 1024,
                ),
                1,
            );
        } finally {
            $this->releaseDescriptors($held);
        }
    }

    #[RunInSeparateProcess]
    public function test_it_sends_all_data_past_what_select_can_watch_once_the_peer_reads(): void
    {
        $this->requireFillableSocket();
        if (!function_exists('pcntl_async_signals')) {
            self::markTestSkipped('The pcntl extension is required to interrupt the wait.');
        }
        $this->boundARunawaySpin();
        $held = $this->holdDescriptorsPastSelect();

        try {
            self::assertStringEndsWith(
                'payload',
                $this->sendAfterASignalDrainsTheSocket(),
            );
        } finally {
            $this->releaseDescriptors($held);
        }
    }

    /**
     * Sends a payload into a full socket that a signal handler drains a second later, returning what the peer got.
     */
    private function sendAfterASignalDrainsTheSocket(): string
    {
        [$local, $remote] = $this->createSocketPair();
        $this->fillSocket($local);

        pcntl_async_signals(true);
        pcntl_signal(
            SIGALRM,
            static function () use ($remote): void {
                // Frees room so the interrupted send can carry on once it resumes.
                stream_set_blocking($remote, false);

                while (fread($remote, 65536) !== '') {
                }
            },
        );
        pcntl_alarm(1);

        try {
            $this->subject->write(
                $local,
                'payload',
                10,
            );
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
        }

        stream_set_blocking($remote, false);
        $drained = '';

        while (($chunk = fread($remote, 65536)) !== '' && $chunk !== false) {
            $drained .= $chunk;
        }

        return $drained;
    }

    /**
     * @param resource $stream
     */
    private function fillSocket($stream): void
    {
        stream_set_blocking($stream, false);

        while (@fwrite($stream, str_repeat('x', 65536)) > 0) {
        }

        stream_set_blocking($stream, true);
    }

    /**
     * @return array{0: resource, 1: resource}
     */
    private function createSocketPair(): array
    {
        $pair = stream_socket_pair(
            DIRECTORY_SEPARATOR === '\\' ? STREAM_PF_INET : STREAM_PF_UNIX,
            STREAM_SOCK_STREAM,
            STREAM_IPPROTO_IP,
        );
        if ($pair === false) {
            self::fail('Failed to create socket pair.');
        }
        [$this->local, $this->remote] = $pair;

        return [
            $pair[0],
            $pair[1],
        ];
    }
}
