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
use FreeDSx\Socket\Exception\WriteTimeoutException;
use FreeDSx\Socket\SocketServerOptions;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\FreeDSx\Socket\Coroutine\RunsInCoroutine;
use Tests\Support\FreeDSx\Socket\Limits\BoundsRunawaySpins;
use Tests\Support\FreeDSx\Socket\Tls\ClosingTlsClient;
use Tests\Support\FreeDSx\Socket\Tls\ServesTls;
use Tests\Support\FreeDSx\Socket\Tls\SlowReadingTlsClient;
use Throwable;

final class TlsWriteTest extends TestCase
{
    use BoundsRunawaySpins;
    use RunsInCoroutine;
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

    public function test_an_untimed_write_throws_when_the_peer_stops_reading_past_the_read_timeout(): void
    {
        [$caught] = $this->writeToAStalledPeer();

        self::assertInstanceOf(
            WriteTimeoutException::class,
            $caught,
        );
    }

    public function test_an_untimed_write_in_a_coroutine_only_loses_data_when_it_throws(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('The swoole extension is required.');
        }
        $caught = null;
        $received = null;

        $this->runInCoroutine(function () use (&$caught, &$received): void {
            [$caught, $received] = $this->writeToAStalledPeer();
        });

        self::assertSame(
            $received < self::LARGE_WRITE,
            $caught instanceof WriteTimeoutException,
            $caught?->getMessage() ?? 'The write did not throw.',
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

    /**
     * @return array{?Throwable, int} What the write threw and the number of bytes the peer got.
     */
    private function writeToAStalledPeer(): array
    {
        // Swoole fails a handshake that asks to capture the certificate of a client without one.
        $server = $this->bindServerForDeferredTls((new SocketServerOptions())
            ->setSslCapturePeerCert(false)
            ->setIdleTimeout(1));
        $client = SlowReadingTlsClient::start(
            $this->port,
            3.0,
        );
        $connection = null;
        $caught = null;

        try {
            $connection = $server->accept(5.0) ?? throw new RuntimeException('The client did not connect.');
            $connection->encrypt(true);
            $connection->write(str_repeat(
                'x',
                self::LARGE_WRITE,
            ));
        } catch (Throwable $e) {
            $caught = $e;
        } finally {
            $connection?->close();
            $server->close();
        }

        return [
            $caught,
            $client->awaitBytesRead(),
        ];
    }
}
