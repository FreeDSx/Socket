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

namespace Tests\Unit\FreeDSx\Socket;

use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Exception\IdleTimeoutException;
use FreeDSx\Socket\Exception\ReadTimeoutException;
use FreeDSx\Socket\Exception\WriteTimeoutException;
use FreeDSx\Socket\Io\BlockingIo;
use FreeDSx\Socket\Io\ConnectionIoInterface;
use FreeDSx\Socket\Io\IoInterface;
use FreeDSx\Socket\Socket;
use FreeDSx\Socket\SocketOptions;
use FreeDSx\Socket\Transport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\FreeDSx\Socket\Coroutine\ReadiesAnotherCoroutine;
use Tests\Support\FreeDSx\Socket\Coroutine\RunsInCoroutine;
use Tests\Support\FreeDSx\Socket\Limits\BoundsRunawaySpins;
use Tests\Support\FreeDSx\Socket\Limits\HoldsDescriptorsPastSelect;
use Tests\Support\FreeDSx\Socket\Platform\RequiresNonWindows;
use Tests\Support\FreeDSx\Socket\Platform\RequiresUnixTransport;
use Tests\Support\FreeDSx\Socket\Tls\GeneratesCertificates;
use Throwable;

final class SocketTest extends TestCase
{
    use RequiresNonWindows;
    use RequiresUnixTransport;
    use GeneratesCertificates;
    use HoldsDescriptorsPastSelect;
    use BoundsRunawaySpins;
    use ReadiesAnotherCoroutine;
    use RunsInCoroutine;

    private const LARGE_WRITE = 8 * 1024 * 1024;

    /**
     * @var resource|null
     */
    private $local;

    /**
     * @var resource|null
     */
    private $remote;

    /**
     * @var resource|null
     */
    private $unixServer;

    private ?string $unixPath = null;

    protected function tearDown(): void
    {
        if (is_resource($this->remote)) {
            fclose($this->remote);
        }
        if (is_resource($this->local)) {
            fclose($this->local);
        }
        if (is_resource($this->unixServer)) {
            fclose($this->unixServer);
        }
        if ($this->unixPath !== null && file_exists($this->unixPath)) {
            @unlink($this->unixPath);
        }
    }

    public function test_it_should_get_the_default_options_for_the_socket(): void
    {
        $subject = new Socket();
        $options = $subject->getOptions();

        self::assertSame(Transport::Tcp, $options->getTransport());
        self::assertSame(389, $options->getPort());
        self::assertFalse($options->isUseSsl());
        self::assertSame(
            STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
            | STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT
            | STREAM_CRYPTO_METHOD_TLS_CLIENT,
            $options->getSslCryptoMethod(),
        );
        self::assertSame('DEFAULT', $options->getSslCiphers());
        self::assertTrue($options->isSslValidateCert());
        self::assertNull($options->getSslAllowSelfSigned());
        self::assertNull($options->getSslCaCert());
        self::assertNull($options->getSslPeerName());
        self::assertSame(3, $options->getTimeoutConnect());
        self::assertSame(15, $options->getTimeoutRead());
        self::assertSame(0, $options->getTimeoutWrite());
        self::assertSame(8192, $options->getBufferSize());
    }

    public function test_a_write_timeout_of_zero_uses_the_unbounded_path(): void
    {
        [$local, $remote] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutWrite(0),
        );

        $subject->write('0123456789');

        self::assertSame(
            '0123456789',
            fread($remote, 10),
        );
    }

    public function test_an_untimed_write_throws_when_the_peer_stops_reading_past_the_read_timeout(): void
    {
        $this->requireBoundedPlainWrite();
        [$local] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(1),
        );

        $this->expectException(WriteTimeoutException::class);

        $subject->write(str_repeat(
            'x',
            self::LARGE_WRITE,
        ));
    }

    public function test_an_untimed_write_that_fails_after_one_timed_out_is_not_reported_as_a_timeout(): void
    {
        $this->requireBoundedPlainWrite();
        [$local, $remote] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(1),
        );
        $caught = [];

        for ($i = 0; $i < 2; $i++) {
            try {
                $subject->write(str_repeat(
                    'x',
                    self::LARGE_WRITE,
                ));
            } catch (ConnectionException $e) {
                $caught[] = $e::class;
            }
            if (is_resource($remote)) {
                fclose($remote);
            }
        }

        self::assertSame(
            [
                WriteTimeoutException::class,
                ConnectionException::class,
            ],
            $caught,
        );
    }

    public function test_an_untimed_write_throws_when_a_signal_handler_closes_its_socket(): void
    {
        $this->requireBoundedPlainWrite();
        if (!function_exists('pcntl_async_signals')) {
            self::markTestSkipped('The pcntl extension is required to deliver a signal mid-write.');
        }
        [$local] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(2),
        );
        pcntl_async_signals(true);
        pcntl_signal(
            SIGALRM,
            static function () use ($subject): void {
                $subject->close(false);
            },
        );
        pcntl_alarm(1);

        $this->expectException(ConnectionException::class);

        try {
            $subject->write(str_repeat(
                'x',
                self::LARGE_WRITE,
            ));
        } finally {
            pcntl_alarm(0);
            pcntl_signal(
                SIGALRM,
                SIG_DFL,
            );
        }
    }

    public function test_an_untimed_write_to_a_peer_that_has_closed_throws(): void
    {
        [$local, $remote] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            new SocketOptions(),
        );
        fclose($remote);

        $this->expectException(ConnectionException::class);

        for ($i = 0; $i < 100; $i++) {
            $subject->write('data');
            usleep(1_000);
        }
    }

    public function test_an_untimed_write_of_a_datagram_that_is_too_large_throws(): void
    {
        $subject = Socket::udp(
            '127.0.0.1',
            (new SocketOptions())->setPort(9),
        );

        $this->expectException(ConnectionException::class);

        $subject->write(str_repeat(
            'x',
            70_000,
        ));
    }

    public function test_a_bounded_write_sends_all_data_when_the_peer_reads(): void
    {
        [$local, $remote] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutWrite(5),
        );

        $subject->write('0123456789');

        self::assertSame(
            '0123456789',
            fread($remote, 10),
        );
        self::assertTrue(stream_get_meta_data($local)['blocked']);
    }

    public function test_a_bounded_write_throws_when_the_peer_stops_reading(): void
    {
        $this->requireFillableSocket();

        [$local] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutWrite(1),
        );

        $this->expectException(WriteTimeoutException::class);

        $subject->write(str_repeat('x', 32 * 1024 * 1024));
    }

    public function test_it_should_create_a_socket(): void
    {
        $subject = Socket::create(
            'www.google.com',
            (new SocketOptions())->setPort(80),
        );

        self::assertTrue($subject->isConnected());
    }

    public function test_it_should_create_a_unix_based_socket(): void
    {
        $path = $this->createUnixServer();

        $subject = Socket::unix($path);

        self::assertSame(Transport::Unix, $subject->getOptions()->getTransport());
    }

    public function test_it_should_create_a_tcp_based_socket(): void
    {
        $subject = Socket::tcp(
            'www.google.com',
            (new SocketOptions())->setPort(80),
        );

        self::assertSame(Transport::Tcp, $subject->getOptions()->getTransport());
    }

    public function test_it_should_create_a_udp_based_socket(): void
    {
        $subject = Socket::udp(
            '8.8.8.8',
            (new SocketOptions())->setPort(53),
        );

        self::assertSame(Transport::Udp, $subject->getOptions()->getTransport());
    }

    public function test_it_should_have_a_default_buffer_size_of_65507_for_UDP(): void
    {
        $subject = Socket::udp(
            '8.8.8.8',
            (new SocketOptions())->setPort(53),
        );

        self::assertSame(65507, $subject->getOptions()->getBufferSize());
    }

    public function test_it_should_tell_whether_or_not_it_is_connected_for_tcp(): void
    {
        $subject = Socket::tcp(
            'www.google.com',
            (new SocketOptions())->setPort(80),
        );

        self::assertTrue($subject->isConnected());
        $subject->close();
        self::assertFalse($subject->isConnected());
    }

    public function test_it_should_tell_whether_or_not_it_is_connected_for_udp(): void
    {
        $subject = Socket::udp(
            'www.google.com',
            (new SocketOptions())->setPort(53),
        );

        self::assertTrue($subject->isConnected());
        $subject->close();
        self::assertFalse($subject->isConnected());
    }

    public function test_it_should_tell_whether_it_is_connected_for_unix(): void
    {
        $path = $this->createUnixServer();
        $subject = Socket::unix($path);

        self::assertTrue($subject->isConnected());
        $subject->close();
        self::assertFalse($subject->isConnected());
    }

    public function test_close_without_shutdown_disconnects_tcp(): void
    {
        $subject = Socket::tcp(
            'www.google.com',
            (new SocketOptions())->setPort(80),
        );

        self::assertTrue($subject->isConnected());
        $subject->close(shutdown: false);
        self::assertFalse($subject->isConnected());
    }

    public function test_close_without_shutdown_disconnects_unix(): void
    {
        $path = $this->createUnixServer();
        $subject = Socket::unix($path);

        self::assertTrue($subject->isConnected());
        $subject->close(shutdown: false);
        self::assertFalse($subject->isConnected());
    }

    public function test_it_should_return_at_most_buffer_size_bytes_per_read(): void
    {
        [$local, $remote] = $this->createSocketPair();
        fwrite($remote, '0123456789');

        $subject = new Socket(
            $local,
            (new SocketOptions())->setBufferSize(4),
        );

        self::assertSame('0123', $subject->read());
        self::assertSame('4567', $subject->read());
        self::assertSame('89', $subject->read());
    }

    public function test_a_read_of_bytes_php_already_holds_takes_nothing_more_from_the_socket(): void
    {
        [$local, $remote] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())
                ->setTimeoutRead(2)
                ->setBufferSize(5000),
        );
        fwrite(
            $remote,
            str_repeat(
                'a',
                6000,
            ),
        );
        $subject->read();
        fwrite(
            $remote,
            str_repeat(
                'b',
                4000,
            ),
        );

        self::assertSame(
            str_repeat(
                'a',
                1000,
            ),
            $subject->read(),
        );
    }

    public function test_it_should_take_nothing_when_no_data_is_available(): void
    {
        [$local] = $this->createSocketPair();
        $subject = new Socket($local);

        self::assertSame(
            '',
            $subject->readAvailable(),
        );
    }

    public function test_it_should_take_the_data_that_is_available(): void
    {
        [$local, $remote] = $this->createSocketPair();
        fwrite(
            $remote,
            'data',
        );
        self::awaitReadableWithoutYielding($local);
        $subject = new Socket($local);

        self::assertSame(
            'data',
            $subject->readAvailable(),
        );
    }

    public function test_it_should_connect_read_and_write_through_the_configured_io(): void
    {
        [$local] = $this->createSocketPair();
        $connection = $this->createMock(ConnectionIoInterface::class);
        $io = $this->createMock(IoInterface::class);
        $options = (new SocketOptions())->setIo($io);

        $io->expects(self::once())
            ->method('connect')
            ->with(
                'example.com',
                $options,
            )
            ->willReturn($local);
        $io->expects(self::once())
            ->method('attach')
            ->with(
                $local,
                $options,
            )
            ->willReturn($connection);
        $connection
            ->method('read')
            ->with(1.5)
            ->willReturn('received');
        $connection
            ->expects(self::once())
            ->method('write')
            ->with('sent');

        $subject = Socket::tcp(
            'example.com',
            $options,
        );
        $subject->write('sent');

        self::assertSame(
            'received',
            $subject->read(1.5),
        );
    }

    public function test_it_should_apply_the_read_timeout_to_the_stream_it_adopts(): void
    {
        [$local] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(1),
        );

        $start = microtime(true);
        fread(
            $local,
            1,
        );

        self::assertTrue($subject->isConnected());
        self::assertLessThan(
            5.0,
            microtime(true) - $start,
        );
    }

    public function test_close_without_shutdown_closes_only_its_own_descriptor(): void
    {
        [$local] = $this->createSocketPair();
        $subject = new Socket($local);

        $subject->close(shutdown: false);

        self::assertFalse(is_resource($local));
    }

    public function test_it_should_return_false_on_a_blocking_read_when_the_peer_has_closed(): void
    {
        [$local, $remote] = $this->createSocketPair();
        fclose($remote);
        $subject = new Socket($local);

        self::assertFalse($subject->read());
    }

    public function test_it_should_throw_an_idle_timeout_when_a_blocking_read_exceeds_the_read_timeout(): void
    {
        [$local] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(1),
        );

        $this->expectException(IdleTimeoutException::class);

        $subject->read();
    }

    public function test_a_blocking_read_dispatches_a_signal_that_arrives_while_it_waits(): void
    {
        if (!function_exists('pcntl_async_signals')) {
            self::markTestSkipped('The pcntl extension is required to deliver a signal mid-read.');
        }

        [$local, $remote] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(5),
        );

        $handled = false;
        pcntl_async_signals(true);
        pcntl_signal(
            SIGALRM,
            function () use (&$handled, $remote): void {
                $handled = true;
                fwrite($remote, 'woke');
            },
        );
        pcntl_alarm(1);

        try {
            $data = $subject->read();
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
        }

        self::assertTrue(
            $handled,
            'The signal handler never ran.',
        );
        self::assertSame(
            'woke',
            $data,
        );
    }

    #[RunInSeparateProcess]
    public function test_a_blocking_read_returns_bytes_waiting_on_a_descriptor_past_what_select_can_watch(): void
    {
        $this->requireNonWindows('Windows select has no descriptor number limit.');
        $this->boundARunawaySpin();
        $held = $this->holdDescriptorsPastSelect();
        [$local, $remote] = $this->createSocketPair();
        fwrite(
            $remote,
            'data',
        );

        try {
            self::assertSame(
                'data',
                (new Socket(
                    $local,
                    (new SocketOptions())->setTimeoutRead(2),
                ))->read(),
            );
        } finally {
            $this->releaseDescriptors($held);
        }
    }

    #[RunInSeparateProcess]
    public function test_a_read_past_what_select_can_watch_waits_without_a_deadline_while_signals_run(): void
    {
        $this->requireNonWindows('Windows select has no descriptor number limit.');
        if (!function_exists('pcntl_async_signals')) {
            self::markTestSkipped('The pcntl extension is required to deliver a signal mid-read.');
        }
        $this->boundARunawaySpin();
        $held = $this->holdDescriptorsPastSelect();
        [$local, $remote] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(0),
        );
        pcntl_async_signals(true);
        pcntl_signal(
            SIGALRM,
            static function () use ($remote): void {
                fwrite(
                    $remote,
                    'woke',
                );
            },
        );
        pcntl_alarm(1);

        try {
            $data = $subject->read();
        } finally {
            pcntl_alarm(0);
            pcntl_signal(
                SIGALRM,
                SIG_DFL,
            );
            $this->releaseDescriptors($held);
        }

        self::assertSame(
            'woke',
            $data,
        );
    }

    #[RunInSeparateProcess]
    public function test_a_read_past_what_select_can_watch_throws_when_its_timeout_passes(): void
    {
        $this->requireNonWindows('Windows select has no descriptor number limit.');
        $this->boundARunawaySpin();
        $held = $this->holdDescriptorsPastSelect();
        [$local] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(5),
        );

        $this->expectException(ReadTimeoutException::class);

        try {
            $subject->read(0.2);
        } finally {
            $this->releaseDescriptors($held);
        }
    }

    #[RunInSeparateProcess]
    public function test_a_read_past_what_select_can_watch_returns_false_when_the_peer_has_closed(): void
    {
        $this->requireNonWindows('Windows select has no descriptor number limit.');
        $this->boundARunawaySpin();
        $held = $this->holdDescriptorsPastSelect();
        [$local, $remote] = $this->createSocketPair();
        fclose($remote);

        try {
            self::assertFalse((new Socket(
                $local,
                (new SocketOptions())->setTimeoutRead(2),
            ))->read());
        } finally {
            $this->releaseDescriptors($held);
        }
    }

    public function test_it_should_leave_the_socket_in_blocking_mode_after_taking_what_is_available(): void
    {
        [$local] = $this->createSocketPair();
        $subject = new Socket($local);

        $subject->readAvailable();

        self::assertTrue(stream_get_meta_data($local)['blocked']);
    }

    public function test_a_blocking_read_throws_a_read_timeout_when_its_own_timeout_passes_first(): void
    {
        [$local] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(5),
        );

        $this->expectException(ReadTimeoutException::class);

        $subject->read(0.2);
    }

    public function test_a_blocking_read_throws_an_idle_timeout_when_the_read_timeout_passes_first(): void
    {
        [$local] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(1),
        );

        $this->expectException(IdleTimeoutException::class);

        $subject->read(5.0);
    }

    public function test_a_blocking_read_returns_data_that_arrives_within_its_own_timeout(): void
    {
        [$local, $remote] = $this->createSocketPair();
        fwrite(
            $remote,
            'data',
        );
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(5),
        );

        self::assertSame(
            'data',
            $subject->read(1.0),
        );
    }

    /**
     * @return array<string, array{float}>
     */
    public static function noTimeLeftProvider(): array
    {
        return [
            'zero' => [0.0],
            'negative' => [-1.0],
        ];
    }

    #[DataProvider('noTimeLeftProvider')]
    public function test_a_blocking_read_with_no_time_left_returns_data_already_received(float $timeout): void
    {
        $this->requireNonWindows('A loopback socket pair on Windows may not have the bytes ready at once.');
        [$local, $remote] = $this->createSocketPair();
        fwrite(
            $remote,
            'data',
        );
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(5),
        );

        self::assertSame(
            'data',
            $subject->read($timeout),
        );
    }

    #[DataProvider('noTimeLeftProvider')]
    public function test_a_blocking_read_with_no_time_left_throws_a_read_timeout_when_nothing_was_received(
        float $timeout,
    ): void {
        [$local] = $this->createSocketPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(5),
        );

        $this->expectException(ReadTimeoutException::class);

        $subject->read($timeout);
    }

    public function test_a_blocking_read_with_its_own_timeout_returns_false_when_the_peer_has_closed(): void
    {
        [$local, $remote] = $this->createSocketPair();
        fclose($remote);
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(5),
        );

        self::assertFalse($subject->read(1.0));
    }

    public function test_a_blocking_read_with_its_own_timeout_puts_back_the_read_timeout_of_the_stream(): void
    {
        [$local, $remote] = $this->createSocketPair();
        fwrite(
            $remote,
            'data',
        );
        $subject = new Socket(
            $local,
            (new SocketOptions())->setTimeoutRead(1),
        );
        $subject->read(0.5);

        $start = microtime(true);
        fread(
            $local,
            1,
        );

        self::assertGreaterThanOrEqual(
            0.9,
            microtime(true) - $start,
        );
    }

    public function test_a_blocking_read_in_a_coroutine_throws_a_read_timeout_when_its_own_timeout_passes_first(): void
    {
        $this->requireSwoole();
        $caught = null;

        $this->runInCoroutine(function () use (&$caught): void {
            [$local, $remote] = $this->createSocketPair();
            $subject = new Socket(
                $local,
                (new SocketOptions())->setTimeoutRead(5),
            );

            try {
                $subject->read(0.2);
            } catch (Throwable $e) {
                $caught = $e;
            } finally {
                fclose($local);
                fclose($remote);
            }
        });

        self::assertInstanceOf(
            ReadTimeoutException::class,
            $caught,
        );
    }

    public function test_a_blocking_read_in_a_coroutine_with_its_own_timeout_puts_back_the_read_timeout_of_the_stream(
    ): void {
        $this->requireSwoole();
        $caught = null;
        $elapsed = 0.0;

        $this->runInCoroutine(function () use (&$caught, &$elapsed): void {
            [$local, $remote] = $this->createSocketPair();
            fwrite(
                $remote,
                'data',
            );
            $subject = new Socket(
                $local,
                (new SocketOptions())->setTimeoutRead(1),
            );

            try {
                $subject->read(0.5);
                $start = microtime(true);
                fread(
                    $local,
                    1,
                );
                $elapsed = microtime(true) - $start;
            } catch (Throwable $e) {
                $caught = $e;
            } finally {
                fclose($local);
                fclose($remote);
            }
        });

        self::assertNull($caught);
        self::assertGreaterThanOrEqual(
            0.9,
            $elapsed,
        );
    }

    public function test_a_blocking_read_in_a_coroutine_takes_waiting_bytes_before_other_ready_coroutines_run(): void
    {
        $this->requireSwoole();
        $outcome = null;
        $caught = null;

        $this->runInCoroutine(function () use (&$outcome, &$caught): void {
            try {
                $outcome = $this->readWithAnotherCoroutineReady(1);
            } catch (Throwable $e) {
                $caught = $e;
            }
        });

        self::assertNull($caught);
        self::assertSame(
            [
                'data',
                false,
            ],
            $outcome,
        );
    }

    public function test_a_second_blocking_read_in_a_row_in_a_coroutine_lets_other_ready_coroutines_run_first(): void
    {
        $this->requireSwoole();
        $outcome = null;
        $caught = null;

        $this->runInCoroutine(function () use (&$outcome, &$caught): void {
            try {
                $outcome = $this->readWithAnotherCoroutineReady(2);
            } catch (Throwable $e) {
                $caught = $e;
            }
        });

        self::assertNull($caught);
        self::assertSame(
            [
                'data',
                true,
            ],
            $outcome,
        );
    }

    public function test_a_read_on_one_socket_does_not_count_towards_the_turn_of_another_sharing_its_io(): void
    {
        $this->requireSwoole();
        $otherRan = null;
        $caught = null;

        $this->runInCoroutine(function () use (&$otherRan, &$caught): void {
            $options = (new SocketOptions())
                ->setTimeoutRead(2)
                ->setIo(new BlockingIo());

            try {
                $first = $this->socketWithAByteWaiting($options);
                $second = $this->socketWithAByteWaiting($options);
                $ran = false;
                $this->readyAnotherCoroutine($ran);
                $first->read();
                $second->read();
                $otherRan = $ran;
            } catch (Throwable $e) {
                $caught = $e;
            }
        });

        self::assertNull($caught);
        self::assertFalse($otherRan);
    }

    public function test_coroutine_read_after_reads_from_the_stream_buffer_lets_other_ready_coroutines_run_first(): void
    {
        $this->requireSwoole();
        $outcome = null;
        $caught = null;

        $this->runInCoroutine(function () use (&$outcome, &$caught): void {
            try {
                $outcome = $this->readWithAnotherCoroutineReady(
                    3,
                    2,
                );
            } catch (Throwable $e) {
                $caught = $e;
            }
        });

        self::assertNull($caught);
        self::assertSame(
            [
                'data',
                true,
            ],
            $outcome,
        );
    }

    public function test_it_should_return_null_for_the_peer_certificate_when_not_connected(): void
    {
        self::assertNull((new Socket())->getPeerCertificate());
    }

    public function test_it_should_return_null_for_the_peer_certificate_when_none_was_presented(): void
    {
        [$local] = $this->createSocketPair();
        $subject = new Socket($local);

        self::assertNull($subject->getPeerCertificate());
    }

    public function test_it_should_not_know_the_peer_address_of_a_socket_pair(): void
    {
        $this->requireNonWindows('A socket pair on Windows is a loopback TCP connection with an address.');
        [$local] = $this->createSocketPair();

        self::assertNull((new Socket($local))->getPeerAddress());
    }

    public function test_it_should_return_the_peer_certificate_when_one_was_presented(): void
    {
        [$local] = $this->createSocketPair();
        [$presented] = $this->generateCertificate();
        stream_context_set_option(
            $local,
            'ssl',
            'peer_certificate',
            $presented,
        );
        $subject = new Socket(
            $local,
            (new SocketOptions())->setUseSsl(true),
        );

        self::assertSame(
            openssl_x509_fingerprint(
                $presented,
                'sha256',
            ),
            hash(
                'sha256',
                (string) $subject->getPeerCertificate()?->getEncoded(),
            ),
        );
    }

    public function test_a_socket_adopting_a_resource_under_ssl_options_is_encrypted(): void
    {
        [$local] = $this->createSocketPair();

        $socket = new Socket(
            $local,
            (new SocketOptions())->setUseSsl(true),
        );

        self::assertTrue($socket->isEncrypted());
    }

    public function test_a_socket_adopting_a_resource_without_ssl_options_is_not_encrypted(): void
    {
        [$local] = $this->createSocketPair();

        $socket = new Socket(
            $local,
            new SocketOptions(),
        );

        self::assertFalse($socket->isEncrypted());
    }

    public function test_an_unconnected_socket_is_not_encrypted_even_under_ssl_options(): void
    {
        $socket = new Socket(
            null,
            (new SocketOptions())->setUseSsl(true),
        );

        self::assertFalse($socket->isEncrypted());
    }

    private function requireBoundedPlainWrite(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Only Linux applies the read timeout to a plain write.');
        }
    }

    /**
     * @return array{0: resource, 1: resource}
     */
    private function createSocketPair(): array
    {
        $domain = DIRECTORY_SEPARATOR === '\\'
            ? STREAM_PF_INET
            : STREAM_PF_UNIX;

        $pair = stream_socket_pair(
            $domain,
            STREAM_SOCK_STREAM,
            STREAM_IPPROTO_IP,
        );
        if ($pair === false) {
            self::fail('Failed to create socket pair.');
        }
        [$this->local, $this->remote] = $pair;

        return [$this->local, $this->remote];
    }

    /**
     * Reads in a row the given number of times, with another coroutine made ready on its own socket before the last.
     *
     * @return array{0: string|false, 1: bool} What the last read returned and whether the other coroutine ran first.
     */
    private function readWithAnotherCoroutineReady(
        int $reads,
        int $readsPerSend = 1,
    ): array {
        [$local, $remote] = $this->createTcpPair();
        $subject = new Socket(
            $local,
            (new SocketOptions())
                ->setTimeoutRead(2)
                ->setBufferSize(4),
        );

        try {
            for ($i = 0; $i < $reads - 1; $i++) {
                if ($i % $readsPerSend === 0) {
                    self::sendAndAwait(
                        $remote,
                        $local,
                        $readsPerSend,
                    );
                }
                $subject->read();
            }
            $otherRan = false;
            $this->readyAnotherCoroutine($otherRan);
            self::sendAndAwait(
                $remote,
                $local,
                $readsPerSend,
            );

            return [
                $subject->read(),
                $otherRan,
            ];
        } finally {
            fclose($local);
            fclose($remote);
        }
    }

    private function socketWithAByteWaiting(SocketOptions $options): Socket
    {
        [$local, $remote] = $this->createTcpPair();
        fwrite(
            $remote,
            'x',
        );
        self::awaitReadableWithoutYielding($local);

        return new Socket(
            $local,
            $options,
        );
    }

    /**
     * Writes enough for the given number of reads and spins without yielding until it is readable at the other end.
     *
     * @param resource $to
     * @param resource $visibleAt
     */
    private static function sendAndAwait(
        $to,
        $visibleAt,
        int $reads,
    ): void {
        fwrite(
            $to,
            str_repeat(
                'data',
                $reads,
            ),
        );
        self::awaitReadableWithoutYielding($visibleAt);
    }

    private function createUnixServer(): string
    {
        $this->requireUnixTransport();
        $this->unixPath = sys_get_temp_dir() . '/freedsx_socket_' . uniqid('', true) . '.sock';
        $server = stream_socket_server('unix://' . $this->unixPath);
        if ($server === false) {
            self::fail('Failed to create unix socket server.');
        }
        $this->unixServer = $server;

        return $this->unixPath;
    }

    private function requireSwoole(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('The swoole extension is required.');
        }
    }
}
