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
use FreeDSx\Socket\SocketServerOptions;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\FreeDSx\Socket\BoundsRunawaySpins;
use Tests\Support\FreeDSx\Socket\Tls\ClosingTlsClient;
use Tests\Support\FreeDSx\Socket\Tls\ServesTls;
use Tests\Support\FreeDSx\Socket\Tls\SlowReadingTlsClient;
use Throwable;

final class TlsWriteTest extends TestCase
{
    use BoundsRunawaySpins;
    use ServesTls;

    private const LARGE_WRITE = 8 * 1024 * 1024;

    protected function setUp(): void
    {
        $this->prepareTls();
    }

    protected function tearDown(): void
    {
        $this->removeTlsFiles();
    }

    #[RunInSeparateProcess]
    public function test_a_timed_write_to_a_tls_peer_that_has_closed_fails_instead_of_spinning(): void
    {
        $this->boundARunawaySpin();
        $server = $this->bindServerForDeferredTls((new SocketServerOptions())->setWriteTimeout(5));
        $client = ClosingTlsClient::start($this->port);
        $caught = null;
        $start = microtime(true);

        try {
            $connection = $server->accept(5.0) ?? throw new RuntimeException('The client did not connect.');
            $connection->encrypt(true);
            $client->awaitExit();
            $start = microtime(true);
            $connection->write(str_repeat(
                'x',
                self::LARGE_WRITE,
            ));
        } catch (Throwable $e) {
            $caught = $e;
        } finally {
            $server->close();
        }
        $elapsed = microtime(true) - $start;

        self::assertInstanceOf(
            ConnectionException::class,
            $caught,
        );
        self::assertLessThan(
            2.0,
            $elapsed,
        );
    }

    public function test_an_untimed_write_right_after_the_handshake_sends_everything_to_a_slow_reader(): void
    {
        $server = $this->bindServerForDeferredTls(new SocketServerOptions());
        $client = SlowReadingTlsClient::start(
            $this->port,
            0.5,
        );

        try {
            $connection = $server->accept(5.0) ?? throw new RuntimeException('The client did not connect.');
            $connection->encrypt(true);
            $connection->write(str_repeat(
                'x',
                self::LARGE_WRITE,
            ));
            $connection->close();
        } finally {
            $server->close();
        }

        self::assertSame(
            self::LARGE_WRITE,
            $client->awaitBytesRead(),
        );
    }

    public function test_a_connection_is_encrypted_once_its_handshake_completes(): void
    {
        $server = $this->bindServerForDeferredTls(new SocketServerOptions());
        $client = SlowReadingTlsClient::start(
            $this->port,
            0.0,
        );

        try {
            $connection = $server->accept(5.0) ?? throw new RuntimeException('The client did not connect.');
            $before = $connection->isEncrypted();
            $connection->encrypt(true);
            $after = $connection->isEncrypted();
            $connection->close();
        } finally {
            $server->close();
        }
        $client->awaitBytesRead();

        self::assertSame(
            [
                false,
                true,
            ],
            [
                $before,
                $after,
            ],
        );
    }
}
