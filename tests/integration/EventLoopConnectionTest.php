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

namespace Tests\Integration\FreeDSx\Socket;

use Closure;
use FreeDSx\EventLoop\EventLoop;
use FreeDSx\EventLoop\Poller\PollerType;
use FreeDSx\EventLoop\TaskGroup;
use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Exception\IdleTimeoutException;
use FreeDSx\Socket\Exception\ReadTimeoutException;
use FreeDSx\Socket\Exception\WriteTimeoutException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FreeDSx\Socket\EventLoop\ConnectsSockets;
use Tests\Support\FreeDSx\Socket\Limits\FillsSendBuffer;
use Tests\Support\FreeDSx\Socket\Platform\RequiresNonWindows;
use Tests\Support\FreeDSx\Socket\Platform\RequiresWindows;

final class EventLoopConnectionTest extends TestCase
{
    use ConnectsSockets;
    use FillsSendBuffer;
    use RequiresNonWindows;
    use RequiresWindows;

    private const LARGE_WRITE = 8 * 1024 * 1024;

    #[DataProvider('pollerProvider')]
    public function test_other_tasks_run_while_a_read_waits(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair();
            $this->loop->spawn(static fn() => $client->write('hello'));

            self::assertSame(
                'hello',
                $server->read(),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_read_returns_false_once_the_peer_has_closed(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair();
            $client->write('last');
            $client->close();

            self::assertSame(
                'last',
                $server->read(),
            );
            self::assertFalse($server->read());
            self::assertFalse($server->isConnected());
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_read_throws_when_its_own_timeout_passes(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair();

            self::assertInstanceOf(
                ReadTimeoutException::class,
                self::catchFrom(static fn() => $server->read(0.01)),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_read_throws_when_the_read_timeout_passes(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair($this->serverOptions()->setIdleTimeout(1));

            self::assertInstanceOf(
                IdleTimeoutException::class,
                self::catchFrom(static fn() => $server->read()),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_taking_what_is_available_does_not_wait(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair();
            $before = $server->readAvailable();
            $client->write('hello');
            self::letDataArrive();

            self::assertSame(
                '',
                $before,
            );
            self::assertSame(
                'hello',
                $server->readAvailable(),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_waiting_read_returns_false_when_another_task_closes_the_socket(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            foreach ([true, false] as $shutdown) {
                [$server, $client] = $this->connectPair();
                $this->loop->spawn(static fn() => $server->close($shutdown));

                self::assertFalse($server->read());
            }
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_second_task_cannot_take_data_from_a_read_that_waits(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair();
            $received = null;
            $reader = new TaskGroup($this->loop);
            $reader->spawn(static function () use ($server, &$received): void {
                $received = $server->read();
            });
            $this->loop->sleep(0.0);
            $client->write('hello');
            self::letDataArrive();

            self::assertSame(
                '',
                $server->readAvailable(),
            );
            self::assertSame(
                'Another task is already reading from the socket.',
                self::catchFrom(static fn() => $server->read())?->getMessage(),
            );
            $reader->wait();
            self::assertSame(
                'hello',
                $received,
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_large_write_reaches_a_slow_reader_whole(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair();
            $data = random_bytes(self::LARGE_WRITE);
            $this->loop->spawn(static function () use ($server, $data): void {
                $server->write($data);
                $server->close();
            });
            $this->loop->sleep(0.02);

            self::assertTrue($data === self::readUntilClosed($client));
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_write_throws_when_the_peer_stops_reading_past_the_write_timeout(PollerType $poller): void
    {
        $this->requireFillableSocket();

        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair($this->serverOptions()->setWriteTimeout(1));

            self::assertInstanceOf(
                WriteTimeoutException::class,
                self::catchFrom(static fn() => $server->write(str_repeat(
                    'x',
                    self::LARGE_WRITE,
                ))),
            );
            self::assertSame(
                'An earlier write to the socket was cut short.',
                self::catchFrom(static fn() => $server->write('next'))?->getMessage(),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_write_without_a_timeout_throws_when_the_peer_stops_reading_past_the_read_timeout(
        PollerType $poller,
    ): void {
        $this->requireFillableSocket();

        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair($this->serverOptions()->setIdleTimeout(1));

            self::assertInstanceOf(
                WriteTimeoutException::class,
                self::catchFrom(static fn() => $server->write(str_repeat(
                    'x',
                    self::LARGE_WRITE,
                ))),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_second_task_cannot_write_into_an_unfinished_write(PollerType $poller): void
    {
        $this->requireFillableSocket();

        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair();
            $data = random_bytes(self::LARGE_WRITE);
            $this->loop->spawn(static function () use ($server, $data): void {
                $server->write($data);
                $server->close();
            });
            $this->loop->sleep(0.0);

            self::assertInstanceOf(
                ConnectionException::class,
                self::catchFrom(static fn() => $server->write('y')),
            );
            self::assertTrue($data === self::readUntilClosed($client));
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_waiting_write_throws_when_another_task_closes_the_socket(PollerType $poller): void
    {
        $this->requireFillableSocket();

        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            foreach ([true, false] as $shutdown) {
                [$server, $client] = $this->connectPair();
                $this->loop->spawn(static fn() => $server->close($shutdown));
                $caught = self::catchFrom(static fn() => $server->write(str_repeat(
                    'x',
                    self::LARGE_WRITE,
                )));

                self::assertInstanceOf(
                    ConnectionException::class,
                    $caught,
                );
                self::assertNotInstanceOf(
                    WriteTimeoutException::class,
                    $caught,
                );
            }
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_write_to_a_peer_that_has_closed_throws(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair();
            $client->close(shutdown: false);
            $caught = self::writeUntilItThrows(
                $server,
                str_repeat(
                    'x',
                    65_536,
                ),
            );

            self::assertInstanceOf(
                ConnectionException::class,
                $caught,
            );
            self::assertNotInstanceOf(
                WriteTimeoutException::class,
                $caught,
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_reads_that_never_have_to_wait_give_other_tasks_a_turn(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair($this->serverOptions()->setBufferSize(1));
            $client->write('hello');
            self::letDataArrive();

            self::assertGreaterThanOrEqual(
                4,
                $this->countTurnsBetween(static fn() => $server->read()),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_writes_that_never_have_to_wait_give_other_tasks_a_turn(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair();

            self::assertGreaterThanOrEqual(
                4,
                $this->countTurnsBetween(static fn() => $server->write('x')),
            );
            $server->close();
            self::assertSame(
                'xxxxx',
                self::readUntilClosed($client),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_data_goes_out_before_the_other_tasks_get_a_turn(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair();
            $this->loop->spawn(static fn() => $server->close());
            $this->useUpTurn();

            $server->write('hello');

            self::assertSame(
                'hello',
                self::readUntilClosed($client),
            );
        });
    }

    public function test_a_wait_outside_of_a_task_throws_instead_of_blocking(): void
    {
        $this->loop = EventLoop::create();
        $server = null;
        $client = null;
        $this->loop->run(function () use (&$server, &$client): void {
            [$server, $client] = $this->connectPair();
        });

        self::assertInstanceOf(
            ConnectionException::class,
            self::catchFrom(static fn() => $server?->read()),
        );
    }

    public function test_writes_that_never_have_to_wait_work_outside_of_a_task(): void
    {
        $this->useLoop(PollerType::Select);
        $pair = [];
        $this->runInLoop(function () use (&$pair): void {
            $pair = $this->connectPair();
        });
        self::assertCount(
            2,
            $pair,
        );
        [$server, $client] = $pair;
        for ($i = 0; $i < 10; $i++) {
            $server->write('x');
        }
        $server->close();

        $this->runInLoop(static function () use ($client): void {
            self::assertSame(
                str_repeat(
                    'x',
                    10,
                ),
                self::readUntilClosed($client),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_connection_that_is_dropped_without_a_close_ends_for_the_peer(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair();
            self::catchFrom(static fn() => $server->read(0.01));
            unset($server);

            self::assertFalse($client->read());
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_closed_connection_has_room_to_send_while_the_peer_does_not_read(PollerType $poller): void
    {
        $this->requireWindows('Only PHP on Windows waits for room to send.');

        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$stream, $server, $client] = $this->connectOverStream($this->serverOptions());
            self::fillSendBuffer($stream);

            $server->close();

            self::assertTrue(self::hasRoomToSend($stream));
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_dropped_connection_has_room_to_send_while_the_peer_does_not_read(PollerType $poller): void
    {
        $this->requireWindows('Only PHP on Windows waits for room to send.');

        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$stream, $server, $client] = $this->connectOverStream($this->serverOptions());
            self::fillSendBuffer($stream);

            unset($server);

            self::assertTrue(self::hasRoomToSend($stream));
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_peer_that_reads_after_the_close_still_gets_everything(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$stream, $server, $client] = $this->connectOverStream($this->serverOptions());
            $sent = self::fillSendBuffer($stream);

            $server->close();
            unset($stream);

            self::assertSame(
                $sent,
                strlen(self::readUntilClosed($client)),
            );
        });
    }
}
