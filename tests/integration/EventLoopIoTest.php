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

use FreeDSx\EventLoop\Poller\PollerType;
use FreeDSx\Socket\Datagram\DatagramServer;
use FreeDSx\Socket\Exception\AcceptException;
use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Socket;
use FreeDSx\Socket\SocketServer;
use FreeDSx\Socket\Transport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\FreeDSx\Socket\EventLoop\ConnectsSockets;
use Tests\Support\FreeDSx\Socket\Limits\ExhaustsDescriptors;
use Tests\Support\FreeDSx\Socket\Limits\HoldsDescriptorsPastSelect;
use Tests\Support\FreeDSx\Socket\Platform\RequiresNonWindows;
use Tests\Support\FreeDSx\Socket\Platform\RequiresUnixTransport;
use Tests\Support\FreeDSx\Socket\Platform\RequiresWindows;
use Tests\Support\FreeDSx\Socket\Platform\ServerWithoutExtensions;

final class EventLoopIoTest extends TestCase
{
    use ConnectsSockets;
    use ExhaustsDescriptors;
    use HoldsDescriptorsPastSelect;
    use RequiresNonWindows;
    use RequiresUnixTransport;
    use RequiresWindows;

    private const SHORTER_THAN_A_TURN = 5_000_000;

    private int $port;

    private string $unixSocket = '';

    protected function setUp(): void
    {
        $this->port = self::freePort();
    }

    protected function tearDown(): void
    {
        if ($this->unixSocket !== '') {
            @unlink($this->unixSocket);
        }
    }

    #[DataProvider('pollerProvider')]
    public function test_other_tasks_run_while_an_accept_waits(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = $this->bindServer();
            $client = null;
            $this->loop->spawn(function () use (&$client): void {
                $client = Socket::tcp(
                    '127.0.0.1',
                    $this->clientOptions()->setPort($this->port),
                );
            });

            self::assertNotNull($server->accept(self::WAIT_SECONDS));
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_an_accept_returns_null_when_no_client_arrives(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            self::assertNull($this->bindServer()->accept(0.01));
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_waiting_for_a_client_leaves_it_to_be_accepted(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = $this->bindServer();
            self::assertFalse($server->awaitClient(0.01));

            $client = Socket::tcp(
                '127.0.0.1',
                $this->clientOptions()->setPort($this->port),
            );

            self::assertTrue($server->awaitClient(self::WAIT_SECONDS));
            self::assertNotNull($server->accept(0.0));
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_waiting_accept_returns_null_when_another_task_closes_the_server(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            foreach ([true, false] as $shutdown) {
                $this->port = self::freePort();
                $server = $this->bindServer();
                $this->loop->spawn(static fn() => $server->close($shutdown));

                self::assertNull($server->accept());
            }
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_clients_that_are_there_already_are_accepted_in_one_turn(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = $this->bindServer();
            $clients = $this->connectFiveClients();
            $started = hrtime(true);
            $turns = $this->countTurnsDuring(static function () use ($server): void {
                for ($i = 0; $i < 5; $i++) {
                    self::assertNotNull($server->accept(self::WAIT_SECONDS));
                }
            });

            // A slow machine can need more than one turn.
            self::assertLessThanOrEqual(
                1 + intdiv(
                    hrtime(true) - $started,
                    self::SHORTER_THAN_A_TURN,
                ),
                $turns,
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_accepts_that_never_have_to_wait_give_other_tasks_a_turn(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = $this->bindServer();
            $clients = $this->connectFiveClients();

            self::assertGreaterThanOrEqual(
                4,
                $this->countTurnsBetween(static fn() => self::assertNotNull($server->accept(self::WAIT_SECONDS))),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    #[RunInSeparateProcess]
    public function test_an_accept_throws_while_no_descriptor_is_free_and_recovers_after(PollerType $poller): void
    {
        $this->requireDescriptorLimits();

        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = $this->bindServer();
            $droppedOnMacOs = stream_socket_client('tcp://127.0.0.1:' . $this->port);
            $waiting = stream_socket_client('tcp://127.0.0.1:' . $this->port);
            $caught = $this->withoutFreeDescriptors(
                static fn() => self::catchFrom(static fn() => $server->accept(self::WAIT_SECONDS)),
            );

            self::assertInstanceOf(
                AcceptException::class,
                $caught,
            );
            self::assertNotNull($server->accept(self::WAIT_SECONDS));
        });
    }

    #[DataProvider('pollerProvider')]
    #[RunInSeparateProcess]
    public function test_a_failed_accept_lets_the_other_tasks_run(PollerType $poller): void
    {
        $this->requireDescriptorLimits();

        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = $this->bindServer();
            $droppedOnMacOs = stream_socket_client('tcp://127.0.0.1:' . $this->port);
            $waiting = stream_socket_client('tcp://127.0.0.1:' . $this->port);
            $hasRun = false;
            $this->loop->spawn(static function () use (&$hasRun): void {
                $hasRun = true;
            });
            $this->withoutFreeDescriptors(
                static fn() => self::catchFrom(static fn() => $server->accept(self::WAIT_SECONDS)),
            );

            self::assertTrue($hasRun);
        });
    }

    #[RequiresPhp('>= 8.6')]
    #[RunInSeparateProcess]
    public function test_an_accept_past_what_select_can_watch_shows_the_application_no_warning(): void
    {
        $this->requireNonWindows('Windows select has no descriptor number limit.');

        $this->useLoop(PollerType::Native);
        $this->runInLoop(function (): void {
            $held = $this->holdDescriptorsPastSelect();
            $server = $this->bindServer();
            $client = stream_socket_client('tcp://127.0.0.1:' . $this->port);
            $warnings = [];
            set_error_handler(static function (
                int $level,
                string $message,
            ) use (&$warnings): bool {
                $warnings[] = $message;

                return true;
            });
            $accepted = $server->accept(self::WAIT_SECONDS);
            restore_error_handler();
            $this->releaseDescriptors($held);

            self::assertNotNull($accepted);
            self::assertSame(
                [],
                $warnings,
            );
        });
    }

    #[RunInSeparateProcess]
    public function test_an_accept_throws_when_the_listener_is_past_what_select_can_watch(): void
    {
        $this->requireNonWindows('Windows select has no descriptor number limit.');

        $this->useLoop(PollerType::Select);
        $this->runInLoop(function (): void {
            $held = $this->holdDescriptorsPastSelect();
            $server = $this->bindServer();
            $caught = self::catchFrom(static fn() => $server->accept(self::WAIT_SECONDS));
            $this->releaseDescriptors($held);

            self::assertInstanceOf(
                AcceptException::class,
                $caught,
            );
        });
    }

    #[RunInSeparateProcess]
    public function test_connecting_past_what_select_can_watch_throws(): void
    {
        $this->requireNonWindows('Windows select has no descriptor number limit.');

        $this->useLoop(PollerType::Select);
        $this->runInLoop(function (): void {
            $server = $this->bindServer();
            $held = $this->holdDescriptorsPastSelect();
            $caught = self::catchFrom(fn() => Socket::tcp(
                '127.0.0.1',
                $this->clientOptions()->setPort($this->port),
            ));
            $this->releaseDescriptors($held);

            self::assertInstanceOf(
                ConnectionException::class,
                $caught,
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_server_that_is_dropped_without_a_close_frees_its_port(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = $this->bindServer();
            $server->accept(0.01);
            unset($server);

            self::assertNull($this->bindServer()->accept(0.01));
        });
    }

    public function test_a_server_refuses_to_use_ssl_while_accepting(): void
    {
        $this->useLoop(PollerType::Select);
        $this->runInLoop(function (): void {
            $this->expectException(ConnectionException::class);

            SocketServer::bindTcp(
                '127.0.0.1',
                $this->port,
                $this->serverOptions()->setUseSsl(true),
            );
        });
    }

    public function test_only_a_server_on_windows_needs_the_sockets_extension(): void
    {
        self::assertSame(
            PHP_OS_FAMILY === 'Windows'
                ? 'A server on an event loop needs the sockets extension on Windows.'
                : ServerWithoutExtensions::STARTED,
            ServerWithoutExtensions::start($this->port),
        );
    }

    #[DataProvider('pollerProvider')]
    public function test_a_client_falls_back_to_the_ipv4_address_of_a_host(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = $this->bindServer();
            $client = Socket::tcp(
                'localhost',
                $this->clientOptions()->setPort($this->port),
            );

            $client->write('hello');

            self::assertSame(
                'hello',
                $server->accept(self::WAIT_SECONDS)?->read(),
            );
        });
    }

    public function test_it_connects_over_ipv6(): void
    {
        $listener = @stream_socket_server('tcp://[::1]:' . $this->port);
        if ($listener === false) {
            self::markTestSkipped('IPv6 is not available.');
        }

        $this->useLoop(PollerType::Select);
        $this->runInLoop(function (): void {
            $client = Socket::tcp(
                '[::1]',
                $this->clientOptions()->setPort($this->port),
            );

            self::assertTrue($client->isConnected());
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_refused_connection_throws(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            foreach (['127.0.0.1', 'localhost'] as $host) {
                self::assertInstanceOf(
                    ConnectionException::class,
                    self::catchFrom(fn() => Socket::tcp(
                        $host,
                        $this->clientOptions()->setPort($this->port),
                    )),
                );
            }
        });
    }

    public function test_other_tasks_run_while_a_connection_is_refused(): void
    {
        $this->requireWindows('Only Windows tries a refused connection again.');

        $this->useLoop(PollerType::Select);
        $this->runInLoop(function (): void {
            $turns = $this->countTurnsDuring(function (): void {
                self::catchFrom(fn() => Socket::tcp(
                    '127.0.0.1',
                    $this->clientOptions()->setPort($this->port),
                ));
            });

            self::assertGreaterThan(
                1,
                $turns,
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_it_connects_over_a_unix_socket(PollerType $poller): void
    {
        $this->requireUnixTransport();
        $this->unixSocket = sys_get_temp_dir() . '/freedsx_socket_' . $this->port;

        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = SocketServer::bindUnix(
                $this->unixSocket,
                $this->serverOptions(),
            );
            $client = Socket::unix(
                $this->unixSocket,
                $this->clientOptions(),
            );
            $client->write('hello');
            $accepted = $server->accept(self::WAIT_SECONDS);

            self::assertSame(
                'hello',
                $accepted?->read(),
            );
            self::assertTrue($accepted->isConnected());
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_it_connects_over_an_abstract_unix_socket(PollerType $poller): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Only Linux has abstract unix sockets.');
        }
        $name = "\0freedsx_socket_" . $this->port;

        $this->useLoop($poller);
        $this->runInLoop(function () use ($name): void {
            $server = SocketServer::bindUnix(
                $name,
                $this->serverOptions(),
            );
            $client = Socket::unix(
                $name,
                $this->clientOptions(),
            );
            $client->write('hello');

            self::assertSame(
                'hello',
                $server->accept(self::WAIT_SECONDS)?->read(),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_writes_over_a_unix_socket_wait_for_a_slow_reader_when_ssl_is_set(PollerType $poller): void
    {
        $this->requireUnixTransport();
        $this->unixSocket = sys_get_temp_dir() . '/freedsx_socket_' . $this->port;

        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = SocketServer::bindUnix(
                $this->unixSocket,
                $this->serverOptions()->setUseSsl(true),
            );
            $client = Socket::unix(
                $this->unixSocket,
                $this->clientOptions(),
            );
            $accepted = $server->accept(self::WAIT_SECONDS);
            self::assertNotNull($accepted);
            $chunk = random_bytes(1_000);
            $this->loop->spawn(static function () use ($accepted, $chunk): void {
                for ($i = 0; $i < 2_000; $i++) {
                    $accepted->write($chunk);
                }
                $accepted->close();
            });
            $this->loop->sleep(0.05);
            $expected = str_repeat(
                $chunk,
                2_000,
            );

            self::assertTrue($expected === self::readUntilClosed($client));
        });
    }

    public function test_a_client_is_cut_off_once_it_renegotiates_too_often(): void
    {
        $this->useLoop(PollerType::Select);
        $listener = stream_socket_server('tcp://127.0.0.1:' . $this->port);
        self::assertNotFalse($listener);
        $this->io()->prepareListener(
            $listener,
            $this->serverOptions(),
        );
        $client = stream_socket_client('tcp://127.0.0.1:' . $this->port);
        self::assertNotFalse($client);
        $accepted = stream_socket_accept(
            $listener,
            self::WAIT_SECONDS,
        );
        self::assertNotFalse($accepted);

        $ssl = stream_context_get_options($accepted)['ssl'];
        self::assertIsArray($ssl);
        self::assertIsCallable($ssl['reneg_limit_callback']);
        $ssl['reneg_limit_callback']($accepted);

        stream_set_timeout(
            $client,
            self::WAIT_SECONDS,
        );
        fread(
            $client,
            1,
        );
        self::assertTrue(feof($client));
    }

    #[DataProvider('pollerProvider')]
    public function test_other_tasks_run_while_a_datagram_server_waits(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = $this->bindDatagramServer();
            $this->loop->spawn(fn() => $this->connectOverUdp($this->port)->write('trap'));
            $datagram = $server->receive(self::WAIT_SECONDS);

            self::assertSame(
                'trap',
                $datagram?->getData(),
            );
            self::assertSame(
                '127.0.0.1',
                $datagram->getSender()?->getIp(),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_other_tasks_run_between_datagrams_that_are_there_already(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = $this->bindDatagramServer();
            $client = $this->connectOverUdp($this->port);
            for ($i = 0; $i < 5; $i++) {
                $client->write('trap');
            }

            $turns = $this->countTurnsDuring(static function () use ($server): void {
                for ($i = 0; $i < 5; $i++) {
                    self::assertNotNull($server->receive(self::WAIT_SECONDS));
                }
            });

            self::assertGreaterThanOrEqual(
                4,
                $turns,
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_waiting_receive_returns_null_when_another_task_closes_the_server(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = $this->bindDatagramServer();
            $this->loop->spawn(static fn() => $server->close(shutdown: false));

            self::assertNull($server->receive());
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_client_still_waits_for_an_answer_after_an_empty_datagram(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $port = self::freePort(Transport::Udp);
            $peer = stream_socket_server(
                'udp://127.0.0.1:' . $port,
                flags: STREAM_SERVER_BIND,
            );
            self::assertNotFalse($peer);
            $client = $this->connectOverUdp($port);
            $client->write('request');
            stream_socket_recvfrom(
                $peer,
                100,
                0,
                $address,
            );
            self::assertIsString($address);
            stream_socket_sendto(
                $peer,
                '',
                0,
                $address,
            );
            $this->loop->spawn(function () use ($peer, $address): void {
                $this->loop->sleep(0.02);
                stream_socket_sendto(
                    $peer,
                    'answer',
                    0,
                    $address,
                );
            });

            self::assertSame(
                'answer',
                $client->read(),
            );
        });
    }

    public function test_a_client_can_send_again_after_a_datagram_was_refused(): void
    {
        $this->useLoop(PollerType::Select);
        $this->runInLoop(function (): void {
            $client = $this->connectOverUdp(self::freePort(Transport::Udp));
            $client->write('lost');
            $this->loop->sleep(0.01);
            self::catchFrom(static fn() => $client->write('refused'));

            self::assertNull(self::catchFrom(static fn() => $client->write('request')));
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_client_reads_a_large_datagram_whole(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $port = self::freePort(Transport::Udp);
            $peer = stream_socket_server(
                'udp://127.0.0.1:' . $port,
                flags: STREAM_SERVER_BIND,
            );
            self::assertNotFalse($peer);
            $client = $this->connectOverUdp($port);
            $client->write('request');
            stream_socket_recvfrom(
                $peer,
                100,
                0,
                $address,
            );
            self::assertIsString($address);
            $response = str_repeat(
                'x',
                9_000,
            );
            stream_socket_sendto(
                $peer,
                $response,
                0,
                $address,
            );

            self::assertSame(
                $response,
                $client->read(),
            );
        });
    }

    /**
     * @return list<resource>
     */
    private function connectFiveClients(): array
    {
        $clients = [];
        for ($i = 0; $i < 5; $i++) {
            $client = stream_socket_client('tcp://127.0.0.1:' . $this->port);
            self::assertNotFalse($client);
            $clients[] = $client;
        }

        return $clients;
    }

    private function bindServer(): SocketServer
    {
        return SocketServer::bindTcp(
            '127.0.0.1',
            $this->port,
            $this->serverOptions(),
        );
    }

    private function bindDatagramServer(): DatagramServer
    {
        $this->port = self::freePort(Transport::Udp);

        return DatagramServer::bind(
            '127.0.0.1',
            $this->port,
            $this->serverOptions(),
        );
    }

    private function connectOverUdp(int $port): Socket
    {
        return Socket::udp(
            '127.0.0.1',
            $this->clientOptions()->setPort($port),
        );
    }
}
