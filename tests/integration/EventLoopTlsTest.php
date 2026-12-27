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
use FreeDSx\EventLoop\TaskGroup;
use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Exception\ReadTimeoutException;
use FreeDSx\Socket\Exception\WriteTimeoutException;
use FreeDSx\Socket\Io\EventLoopIo;
use FreeDSx\Socket\Socket;
use FreeDSx\Socket\SocketOptions;
use FreeDSx\Socket\SocketServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FreeDSx\Socket\EventLoop\ConnectsSockets;
use Tests\Support\FreeDSx\Socket\Limits\FillsSendBuffer;
use Tests\Support\FreeDSx\Socket\Platform\RequiresWindows;
use Tests\Support\FreeDSx\Socket\Tls\ServesTls;

final class EventLoopTlsTest extends TestCase
{
    use ConnectsSockets;
    use FillsSendBuffer;
    use RequiresWindows;
    use ServesTls;

    private const LARGE_WRITE = 8 * 1024 * 1024;

    /**
     * A record header that announces more bytes than ever follow it.
     */
    private const PARTIAL_RECORD = "\x17\x03\x03\x04\x00partial";

    protected function setUp(): void
    {
        $this->prepareTls();
    }

    protected function tearDown(): void
    {
        $this->removeTlsFiles();
    }

    #[DataProvider('pollerProvider')]
    public function test_a_large_write_reaches_a_slow_reader_whole(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectEncryptedPair();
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
    public function test_a_closed_connection_has_room_to_send_while_the_peer_does_not_read(PollerType $poller): void
    {
        $this->requireWindows('Only PHP on Windows waits for room to send.');

        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$stream, $server, $client] = $this->connectOverStream(
                $this->serverOptions()
                    ->setSslCert($this->certFile)
                    ->setSslCertKey($this->keyFile),
            );
            $this->encryptPair(
                $server,
                $client,
            );
            self::fillSendBuffer($stream);

            $server->close();

            self::assertTrue(self::hasRoomToSend($stream));
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_write_to_a_peer_that_has_closed_throws_when_the_application_hides_errors(
        PollerType $poller,
    ): void {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectEncryptedPair();
            $client->close();
            set_error_handler(static fn(): bool => true);
            try {
                self::assertWritingFailsWithoutATimeout($server);
            } finally {
                restore_error_handler();
            }
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_write_throws_when_the_peer_leaves_while_another_task_reads(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectEncryptedPair();
            $this->loop->spawn(static fn() => $server->read());
            $this->loop->spawn(function () use ($client): void {
                $this->loop->sleep(0.05);
                self::sayGoodbye($client);
            });

            self::assertWritingFailsWithoutATimeout($server);
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_write_throws_when_the_peer_breaks_the_protocol(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client, $stream] = $this->connectWithClientStream();
            $this->loop->spawn(static fn() => $server->read());
            $this->loop->spawn(static fn() => self::readUntilClosed($client));
            stream_socket_sendto(
                $stream,
                'This is not TLS.',
            );

            self::assertWritingFailsWithoutATimeout($server);
            $server->close();
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_peer_that_breaks_the_protocol_does_not_end_another_connection(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client, $stream] = $this->connectWithClientStream();
            $this->leaveTlsErrorBehind();
            self::assertTrue($server->isConnected());

            $this->loop->spawn(function () use ($stream): void {
                $this->leaveTlsErrorBehind();
                stream_socket_sendto(
                    $stream,
                    self::PARTIAL_RECORD,
                );
            });
            self::assertInstanceOf(
                ReadTimeoutException::class,
                self::catchFrom(static fn() => $server->read(1.0)),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_reads_keep_returning_false_after_the_peer_has_left(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectEncryptedPair();
            [$idle, $idleClient] = $this->connectEncryptedPair();
            $this->loop->spawn(static fn() => self::sayGoodbye($client));

            self::assertFalse($server->read());
            self::assertSame(
                '',
                $idle->readAvailable(),
            );
            self::assertFalse($server->read());
            self::assertFalse($server->isConnected());
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_checking_the_connection_takes_nothing_from_a_read_that_waits(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectEncryptedPair();
            $this->loop->spawn(static function () use ($server, $client): void {
                $client->write('hello');
                self::letDataArrive();
                self::assertTrue($server->isConnected());
            });

            self::assertSame(
                'hello',
                $server->read(),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_each_client_keeps_its_own_certificate(PollerType $poller): void
    {
        [$aliceCert, $aliceKey] = $this->writeCertificate('alice');
        [$bobCert, $bobKey] = $this->writeCertificate('bob');
        $trusted = $this->tempFile();
        file_put_contents(
            $trusted,
            file_get_contents($aliceCert) . file_get_contents($bobCert),
        );

        $this->useLoop($poller);
        $this->runInLoop(function () use ($aliceCert, $aliceKey, $bobCert, $bobKey, $trusted): void {
            $server = $this->bindServerForDeferredTls(
                $this->serverOptions()
                    ->setSslValidateCert(true)
                    ->setSslCaCert($trusted),
            );
            [$alice, $aliceClient] = $this->connectEncryptedTo(
                $server,
                $this->clientOptions()
                    ->setSslCert($aliceCert)
                    ->setSslCertKey($aliceKey),
            );
            [$bob, $bobClient] = $this->connectEncryptedTo(
                $server,
                $this->clientOptions()
                    ->setSslCert($bobCert)
                    ->setSslCertKey($bobKey),
            );

            self::assertSame(
                ['alice', 'bob'],
                [
                    self::commonNameOf($alice),
                    self::commonNameOf($bob),
                ],
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_silent_handshake_does_not_hold_up_another_client(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = $this->bindServerForDeferredTls($this->serverOptions());
            [$waiting, $silent] = $this->connectTo(
                $server,
                $this->clientOptions()->setPort($this->port),
            );
            $failure = null;
            $this->loop->spawn(static function () use ($waiting, &$failure): void {
                $failure = self::catchFrom(static fn() => $waiting->encrypt(true));
            });

            [$other, $client] = $this->connectEncryptedTo(
                $server,
                $this->clientOptions(),
            );
            $client->write('hello');

            self::assertSame(
                'hello',
                $other->read(),
            );
            self::assertNull($failure);
            $silent->close();
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_handshake_throws_when_the_peer_stays_silent_past_its_timeout(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair($this->serverOptions()->setTimeoutHandshake(1));

            self::assertInstanceOf(
                ConnectionException::class,
                self::catchFrom(static fn() => $server->encrypt(true)),
            );
            self::assertFalse($server->isEncrypted());
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_handshake_throws_when_the_peer_leaves(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            foreach (['', "\x16\x03\x01"] as $sent) {
                [$server, $client] = $this->connectPair($this->serverOptions()->setTimeoutHandshake(0));
                $this->loop->spawn(static function () use ($client, $sent): void {
                    $client->write($sent);
                    $client->close(shutdown: false);
                });

                self::assertInstanceOf(
                    ConnectionException::class,
                    self::catchFrom(static fn() => $server->encrypt(true)),
                );
            }
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_another_task_cannot_write_during_a_handshake(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair();
            $this->loop->spawn(static fn() => self::catchFrom(static fn() => $server->encrypt(true)));
            $this->loop->sleep(0.0);

            self::assertInstanceOf(
                ConnectionException::class,
                self::catchFrom(static fn() => $server->write('in clear')),
            );
            $server->close();
            self::assertSame(
                '',
                self::readUntilClosed($client),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_handshake_cannot_take_data_from_a_read_that_waits(PollerType $poller): void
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
                'Another task is already reading from the socket.',
                self::catchFrom(static fn() => $server->encrypt(true))?->getMessage(),
            );
            $reader->wait();
            self::assertSame(
                'hello',
                $received,
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_waiting_handshake_throws_when_another_task_closes_the_socket(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            [$server, $client] = $this->connectPair();
            $this->loop->spawn(static fn() => $server->close());

            self::assertInstanceOf(
                ConnectionException::class,
                self::catchFrom(static fn() => $server->encrypt(true)),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_client_can_connect_with_tls_from_the_start(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $this->serveOneTlsClient('hello');
            $client = Socket::tcp(
                '127.0.0.1',
                $this->verifyingOptions()->setSslPeerName('peer.test'),
            );

            self::assertTrue($client->isEncrypted());
            self::assertSame(
                'peer.test',
                self::commonNameOf($client),
            );
            self::assertSame(
                'hello',
                $client->read(),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_client_with_tls_from_the_start_throws_when_the_server_stops_reading(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $server = $this->bindServerForDeferredTls($this->serverOptions());
            $peer = null;
            $this->loop->spawn(static function () use ($server, &$peer): void {
                $peer = $server->accept(self::WAIT_SECONDS)?->encrypt(true);
            });
            $client = Socket::tcp(
                '127.0.0.1',
                $this->verifyingOptions()
                    ->setSslPeerName('peer.test')
                    ->setTimeoutWrite(1),
            );

            self::assertInstanceOf(
                WriteTimeoutException::class,
                self::catchFrom(static fn() => $client->write(str_repeat(
                    'x',
                    self::LARGE_WRITE,
                ))),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_client_refuses_a_server_with_a_certificate_for_another_host(PollerType $poller): void
    {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $this->serveOneTlsClient('hello');

            self::assertInstanceOf(
                ConnectionException::class,
                self::catchFrom(fn() => Socket::tcp(
                    '127.0.0.1',
                    $this->verifyingOptions(),
                )),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_a_client_checks_the_name_of_the_host_whichever_of_its_addresses_it_reaches(
        PollerType $poller,
    ): void {
        [$this->certFile, $this->keyFile] = $this->writeCertificate('localhost');

        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $this->serveOneTlsClient('hello');
            $client = Socket::tcp(
                'localhost',
                $this->verifyingOptions(),
            );

            self::assertSame(
                'hello',
                $client->read(),
            );
        });
    }

    #[DataProvider('pollerProvider')]
    public function test_connecting_again_with_the_same_context_checks_the_name_of_the_new_host(
        PollerType $poller,
    ): void {
        [$this->certFile, $this->keyFile] = $this->writeCertificate('localhost');

        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $io = new EventLoopIo($this->loop);
            $options = $this->verifyingOptions();
            $context = stream_context_create(['ssl' => $options->toStreamContextSslOptions()]);
            $this->serveOneTlsClient('hello');
            $io->connect(
                'localhost',
                $options,
                $context,
            );
            $this->serveOneTlsClient('hello');

            self::assertInstanceOf(
                ConnectionException::class,
                self::catchFrom(static fn() => $io->connect(
                    '127.0.0.1',
                    $options,
                    $context,
                )),
            );
        });
    }

    private static function assertWritingFailsWithoutATimeout(Socket $socket): void
    {
        $caught = self::writeUntilItThrows(
            $socket,
            str_repeat(
                'x',
                self::LARGE_WRITE,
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
    }

    private function serveOneTlsClient(string $greeting): void
    {
        $server = $this->bindServerForDeferredTls($this->serverOptions());
        $this->loop->spawn(static function () use ($server, $greeting): void {
            $client = $server->accept(self::WAIT_SECONDS);
            $server->close();
            self::catchFrom(static fn() => $client?->encrypt(true)->write($greeting));
        });
    }

    /**
     * OpenSSL keeps the errors of all connections in one queue.
     */
    private function leaveTlsErrorBehind(): void
    {
        [$server, $client, $stream] = $this->connectWithClientStream();
        $this->loop->spawn(static fn() => stream_socket_sendto(
            $stream,
            'This is not TLS.',
        ));

        self::assertFalse($server->read());
    }

    /**
     * Unread data would turn the goodbye into a reset.
     */
    private static function sayGoodbye(Socket $client): void
    {
        self::letDataArrive();
        while ($client->readAvailable() !== '') {
            continue;
        }
        $client->close(shutdown: false);
    }

    private function verifyingOptions(): SocketOptions
    {
        return $this->clientOptions()
            ->setPort($this->port)
            ->setUseSsl(true)
            ->setSslValidateCert(true)
            ->setSslCaCert($this->certFile);
    }

    /**
     * @return array{Socket, Socket} The server's end of the connection and the client's.
     */
    private function connectEncryptedPair(): array
    {
        $server = $this->bindServerForDeferredTls($this->serverOptions());

        try {
            return $this->connectEncryptedTo(
                $server,
                $this->clientOptions(),
            );
        } finally {
            $server->close();
        }
    }

    /**
     * @return array{Socket, Socket} The server's end of the connection and the client's.
     */
    private function connectEncryptedTo(
        SocketServer $server,
        SocketOptions $clientOptions,
    ): array {
        $pair = $this->connectTo(
            $server,
            $clientOptions->setPort($this->port),
        );
        $this->encryptPair(...$pair);

        return $pair;
    }

    /**
     * @return array{Socket, Socket, resource} The server's end of the connection, the client's and the client's stream.
     */
    private function connectWithClientStream(): array
    {
        $listener = $this->bindServerForDeferredTls($this->serverOptions());
        $options = $this->clientOptions();
        $stream = stream_socket_client(
            'tcp://127.0.0.1:' . $this->port,
            context: stream_context_create(['ssl' => $options->toStreamContextSslOptions()]),
        );
        self::assertNotFalse($stream);
        $client = new Socket(
            $stream,
            $options,
        );
        $server = $listener->accept(self::WAIT_SECONDS);
        self::assertNotNull($server);
        $listener->close();
        $this->encryptPair(
            $server,
            $client,
        );

        return [$server, $client, $stream];
    }

    /**
     * @return string|list<string>|null
     */
    private static function commonNameOf(Socket $socket): string|array|null
    {
        return $socket->getPeerCertificate()?->getSubject()['CN'] ?? null;
    }
}
