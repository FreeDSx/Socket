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

namespace Tests\Support\FreeDSx\Socket\EventLoop;

use Closure;
use FreeDSx\EventLoop\TaskGroup;
use FreeDSx\Socket\Socket;
use FreeDSx\Socket\SocketOptions;
use FreeDSx\Socket\SocketServer;
use FreeDSx\Socket\SocketServerOptions;
use Tests\Support\FreeDSx\Socket\FindsFreePort;
use Throwable;

trait ConnectsSockets
{
    use FindsFreePort;
    use RunsOnEventLoop;

    /**
     * @return array{Socket, Socket} The server's end of the connection and the client's.
     */
    private function connectPair(
        ?SocketServerOptions $serverOptions = null,
        ?SocketOptions $clientOptions = null,
    ): array {
        $port = self::freePort();
        $server = SocketServer::bindTcp(
            '127.0.0.1',
            $port,
            $serverOptions ?? $this->serverOptions(),
        );

        try {
            return $this->connectTo(
                $server,
                ($clientOptions ?? $this->clientOptions())->setPort($port),
            );
        } finally {
            $server->close();
        }
    }

    /**
     * @return array{Socket, Socket} The server's end of the connection and the client's.
     */
    private function connectTo(
        SocketServer $server,
        SocketOptions $clientOptions,
    ): array {
        $client = Socket::tcp(
            '127.0.0.1',
            $clientOptions,
        );
        $accepted = $server->accept(self::WAIT_SECONDS);
        self::assertNotNull($accepted);

        return [$accepted, $client];
    }

    /**
     * @return array{resource, Socket, Socket} The stream of the server's end, the server's end and the client's.
     */
    private function connectOverStream(SocketServerOptions $serverOptions): array
    {
        $io = $serverOptions->getIo();
        $port = self::freePort();
        $listener = stream_socket_server(
            'tcp://127.0.0.1:' . $port,
            context: stream_context_create(['ssl' => $serverOptions->toStreamContextSslOptions()]),
        );
        self::assertIsResource($listener);
        $io->prepareListener(
            $listener,
            $serverOptions,
        );
        $client = Socket::tcp(
            '127.0.0.1',
            $this->clientOptions()->setPort($port),
        );
        $stream = $io->accept(
            $listener,
            self::WAIT_SECONDS,
        );
        self::assertIsResource($stream);

        return [
            $stream,
            new Socket(
                $stream,
                $serverOptions,
            ),
            $client,
        ];
    }

    private function encryptPair(
        Socket $server,
        Socket $client,
    ): void {
        $group = new TaskGroup($this->loop);
        $group->spawn(static fn() => $client->encrypt(true));
        $server->encrypt(true);

        self::assertTrue($group->wait(self::WAIT_SECONDS));
    }

    /**
     * Blocks the loop to keep it from noticing the data.
     */
    private static function letDataArrive(): void
    {
        usleep(20_000);
    }

    /**
     * Windows takes any single write whole.
     */
    private static function writeUntilItThrows(
        Socket $socket,
        string $data,
    ): ?Throwable {
        return self::catchFrom(static function () use ($socket, $data): void {
            for ($i = 0; $i < 10_000; $i++) {
                $socket->write($data);
            }
        });
    }

    private static function catchFrom(Closure $call): ?Throwable
    {
        try {
            $call();
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    }

    private static function readUntilClosed(Socket $socket): string
    {
        $received = '';
        while (($data = $socket->read()) !== false) {
            $received .= $data;
        }

        return $received;
    }
}
