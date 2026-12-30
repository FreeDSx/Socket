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
use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Exception\WaitCancelledException;
use FreeDSx\Socket\Io\EventLoopIo;
use FreeDSx\Socket\Socket;
use FreeDSx\Socket\SocketPool;
use FreeDSx\Socket\SocketPoolOptions;
use FreeDSx\Socket\SocketServerOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use SplQueue;
use Tests\Support\FreeDSx\Socket\EventLoop\Runner\LoopRunnerInterface;
use Tests\Support\FreeDSx\Socket\EventLoop\Runner\ReactRunner;
use Tests\Support\FreeDSx\Socket\EventLoop\RunsOnEachLoop;
use Tests\Support\FreeDSx\Socket\Limits\FillsSendBuffer;
use Tests\Support\FreeDSx\Socket\Tls\ServesTls;
use Throwable;

use function React\Async\async;

final class StreamWaiterTest extends TestCase
{
    use FillsSendBuffer;
    use RunsOnEachLoop;
    use ServesTls;

    private const LARGE_WRITE = 8 * 1024 * 1024;

    protected function tearDown(): void
    {
        $this->removeTlsFiles();
    }

    #[DataProvider('runnerProvider')]
    public function test_clients_wait_for_their_answers_side_by_side(LoopRunnerInterface $runner): void
    {
        $this->useRunner($runner);
        $this->runInLoop(function (): void {
            [$first, $firstPeer] = $this->connect();
            [$second, $secondPeer] = $this->connect();
            /** @var SplQueue<string|false> $answers */
            $answers = new SplQueue();
            $this->runner->spawn(static fn() => $answers->enqueue($first->read()));
            $this->runner->spawn(static fn() => $answers->enqueue($second->read()));
            $this->runner->getWaiter()->pause(0.01);

            fwrite(
                $secondPeer,
                'second',
            );
            $this->awaitCount(
                1,
                $answers,
            );
            fwrite(
                $firstPeer,
                'first',
            );
            $this->awaitCount(
                2,
                $answers,
            );

            self::assertSame(
                ['second', 'first'],
                iterator_to_array($answers),
            );
        });
    }

    #[DataProvider('runnerProvider')]
    public function test_releasing_a_stream_ends_both_of_its_waits(LoopRunnerInterface $runner): void
    {
        $this->useRunner($runner);
        $this->runInLoop(function (): void {
            [$stream, $peer] = self::connectStreams();
            self::fillSendBuffer($stream);
            $waiter = $this->runner->getWaiter();
            /** @var SplQueue<bool> $isReady */
            $isReady = new SplQueue();
            $this->runner->spawn(static fn() => $isReady->enqueue($waiter->awaitReadable(
                $stream,
                null,
            )));
            $this->runner->spawn(static fn() => $isReady->enqueue($waiter->awaitWritable(
                $stream,
                null,
            )));
            $waiter->pause(0.01);

            $waiter->release($stream);
            fclose($stream);
            $this->awaitCount(
                2,
                $isReady,
            );

            self::assertSame(
                [false, false],
                iterator_to_array($isReady),
            );
            fclose($peer);
        });
    }

    #[DataProvider('runnerProvider')]
    public function test_a_write_waits_for_room_and_reaches_the_peer_whole(LoopRunnerInterface $runner): void
    {
        $this->useRunner($runner);
        $this->runInLoop(function (): void {
            [$client, $peer] = $this->connect();
            $data = random_bytes(self::LARGE_WRITE);
            $this->runner->spawn(static fn() => $client->write($data)->close());
            $this->runner->getWaiter()->pause(0.01);

            self::assertTrue($data === $this->readUntilClosed($peer));
        });
    }

    #[DataProvider('runnerProvider')]
    public function test_a_client_encrypts_its_connection(LoopRunnerInterface $runner): void
    {
        $this->prepareTls();
        $this->useRunner($runner);
        $this->runInLoop(function (): void {
            $io = new EventLoopIo($this->runner->getWaiter());
            $server = $this->bindServerForDeferredTls((new SocketServerOptions())->setIo($io));
            $this->runner->spawn(static function () use ($server): void {
                $accepted = $server->accept(self::WAIT_SECONDS);
                $accepted?->encrypt(true)->write('hello');
            });
            $client = Socket::tcp(
                '127.0.0.1',
                $this->clientOptions()
                    ->setPort($this->port)
                    ->setUseSsl(true),
            );

            self::assertTrue($client->isEncrypted());
            self::assertSame(
                'hello',
                $client->read(),
            );
            $server->close();
        });
    }

    #[DataProvider('runnerProvider')]
    public function test_a_refused_connection_fails(LoopRunnerInterface $runner): void
    {
        $this->useRunner($runner);
        $this->runInLoop(function (): void {
            $this->expectException(ConnectionException::class);
            $this->expectExceptionMessage('The connection was refused or the host cannot be reached.');

            Socket::tcp(
                '127.0.0.1',
                $this->clientOptions()->setPort(self::freePort()),
            );
        });
    }

    public function test_cancelling_a_reactphp_task_ends_the_read_of_its_client(): void
    {
        $this->useRunner(new ReactRunner());
        $this->runInLoop(function (): void {
            [$client, $peer] = $this->connect();
            /** @var SplQueue<Throwable> $failures */
            $failures = new SplQueue();
            $read = self::startReactTask(
                static fn() => $client->read(),
                $failures,
            );
            $read->cancel();
            fwrite(
                $peer,
                'hello',
            );

            self::assertEndedByCancel($failures);
            self::assertSame(
                'hello',
                $client->read(),
            );
        });
    }

    public function test_cancelling_a_reactphp_task_does_not_try_the_next_server(): void
    {
        $this->useRunner(new ReactRunner());
        $this->runInLoop(function (): void {
            $port = self::freePort();
            $listener = stream_socket_server('tcp://127.0.0.1:' . $port);
            self::assertNotFalse($listener);
            $options = $this->clientOptions()
                ->setPort($port)
                ->setUseSsl(true);
            $pool = new SocketPool(
                (new SocketPoolOptions($options))->setServers(['127.0.0.1', '127.0.0.1']),
            );
            /** @var SplQueue<Throwable> $failures */
            $failures = new SplQueue();
            $connect = self::startReactTask(
                static fn() => $pool->connect(),
                $failures,
            );
            $this->runner->getWaiter()->awaitReadable(
                $listener,
                self::WAIT_SECONDS,
            );
            $this->runner->getWaiter()->pause(0.01);
            $connect->cancel();

            self::assertEndedByCancel($failures);
        });
    }

    #[DataProvider('runnerProvider')]
    public function test_the_loop_ends_once_a_read_has_its_answer(LoopRunnerInterface $runner): void
    {
        $this->useRunner($runner);
        $started = hrtime(true);
        $runner->runUntilIdle(function (): void {
            [$client, $peer] = $this->connect();
            $this->runner->spawn(function () use ($peer): void {
                $this->runner->getWaiter()->pause(0.01);
                fwrite(
                    $peer,
                    'hello',
                );
            });

            self::assertSame(
                'hello',
                $client->read(self::TEST_SECONDS),
            );
        });

        self::assertLessThan(
            self::WAIT_SECONDS * 1_000_000_000,
            hrtime(true) - $started,
        );
    }

    /**
     * @param SplQueue<Throwable> $failures
     * @return PromiseInterface<mixed>
     */
    private static function startReactTask(
        Closure $call,
        SplQueue $failures,
    ): PromiseInterface {
        return async(static function () use ($call, $failures): void {
            try {
                $call();
            } catch (Throwable $e) {
                $failures->enqueue($e);
            }
        })();
    }

    /**
     * @param SplQueue<Throwable> $failures
     */
    private static function assertEndedByCancel(SplQueue $failures): void
    {
        self::assertCount(
            1,
            $failures,
        );
        self::assertInstanceOf(
            WaitCancelledException::class,
            $failures->dequeue(),
        );
    }

    /**
     * @return array{Socket, resource} The client and the stream of its peer.
     */
    private function connect(): array
    {
        $port = self::freePort();
        $listener = stream_socket_server('tcp://127.0.0.1:' . $port);
        self::assertNotFalse($listener);
        $client = Socket::tcp(
            '127.0.0.1',
            $this->clientOptions()->setPort($port),
        );

        return [$client, self::acceptFrom($listener)];
    }

    /**
     * @return array{resource, resource}
     */
    private static function connectStreams(): array
    {
        $address = 'tcp://127.0.0.1:' . self::freePort();
        $listener = stream_socket_server($address);
        self::assertNotFalse($listener);
        $stream = stream_socket_client($address);
        self::assertNotFalse($stream);
        stream_set_blocking(
            $stream,
            false,
        );

        return [$stream, self::acceptFrom($listener)];
    }

    /**
     * @param resource $listener
     * @return resource
     */
    private static function acceptFrom($listener)
    {
        $accepted = stream_socket_accept(
            $listener,
            self::WAIT_SECONDS,
        );
        self::assertNotFalse($accepted);

        return $accepted;
    }

    /**
     * @param resource $stream
     */
    private function readUntilClosed($stream): string
    {
        stream_set_blocking(
            $stream,
            false,
        );
        $data = '';
        while (!feof($stream)) {
            $this->runner->getWaiter()->awaitReadable(
                $stream,
                self::WAIT_SECONDS,
            );
            $data .= (string) stream_get_contents($stream);
        }

        return $data;
    }
}
