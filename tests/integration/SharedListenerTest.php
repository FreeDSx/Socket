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

use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Socket;
use FreeDSx\Socket\SocketOptions;
use FreeDSx\Socket\SocketServer;
use FreeDSx\Socket\SocketServerOptions;
use PHPUnit\Framework\TestCase;
use Tests\Support\FreeDSx\Socket\Platform\RequiresWindows;
use Tests\Support\FreeDSx\Socket\Tls\ServesTls;
use Tests\Support\FreeDSx\Socket\Tls\SharedListenerServer;

final class SharedListenerTest extends TestCase
{
    use RequiresWindows;
    use ServesTls;

    protected function setUp(): void
    {
        $this->requireWindows('Other systems let a process inherit a listener instead.');
        $this->prepareTls();
    }

    protected function tearDown(): void
    {
        $this->removeTlsFiles();
    }

    public function test_another_process_serves_clients_after_the_one_that_shared_the_listener_closed_it(): void
    {
        $server = $this->bindServerForDeferredTls(new SocketServerOptions());
        $other = SharedListenerServer::start(
            $this->certFile,
            $this->keyFile,
        );
        $shared = $server->shareWith($other->processId);
        $other->handOver($shared->id());

        self::assertSame(
            (string) $other->processId,
            $this->answerToClient(),
        );

        $shared->release();
        $server->close(shutdown: false);

        self::assertSame(
            (string) $other->processId,
            $this->answerToClient(),
        );
        self::assertSame(
            0,
            $other->awaitExit(),
        );
    }

    public function test_a_listener_cannot_be_opened_once_its_share_was_dropped(): void
    {
        $server = $this->bindServerForDeferredTls(new SocketServerOptions());
        $id = $server->shareWith((int) getmypid())->id();

        $this->expectException(ConnectionException::class);

        SocketServer::fromShared($id);
    }

    private function answerToClient(): string|false
    {
        $client = Socket::tcp(
            '127.0.0.1',
            (new SocketOptions())
                ->setPort($this->port)
                ->setUseSsl(true)
                ->setSslValidateCert(false)
                ->setTimeoutRead(10),
        );

        try {
            return $client->read();
        } finally {
            $client->close();
        }
    }
}
