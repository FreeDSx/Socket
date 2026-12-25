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
use FreeDSx\Socket\Exception\IdleTimeoutException;
use FreeDSx\Socket\Exception\ReadTimeoutException;
use FreeDSx\Socket\SocketServerOptions;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\FreeDSx\Socket\Coroutine\RunsInCoroutine;
use Tests\Support\FreeDSx\Socket\Tls\PartialTlsRecordClient;
use Tests\Support\FreeDSx\Socket\Tls\ServesTls;
use Throwable;

final class TlsReadTimeoutTest extends TestCase
{
    use RunsInCoroutine;
    use ServesTls;

    protected function setUp(): void
    {
        if (!extension_loaded('sockets')) {
            self::markTestSkipped('The sockets extension is required.');
        }
        $this->prepareTls();
    }

    protected function tearDown(): void
    {
        $this->removeTlsFiles();
    }

    public function test_a_partial_tls_record_does_not_hold_a_read_past_its_own_timeout(): void
    {
        [$caught, $elapsed] = $this->readWhileTheClientSendsAPartialRecord();

        self::assertInstanceOf(
            ReadTimeoutException::class,
            $caught,
        );
        self::assertLessThan(
            3.0,
            $elapsed,
        );
    }

    public function test_a_partial_tls_record_does_not_hold_a_read_in_a_coroutine_past_its_own_timeout(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('The swoole extension is required.');
        }
        $result = [null, 0.0];

        $this->runInCoroutine(function () use (&$result): void {
            $result = $this->readWhileTheClientSendsAPartialRecord();
        });
        [$caught, $elapsed] = $result;

        self::assertInstanceOf(
            ReadTimeoutException::class,
            $caught,
        );
        self::assertLessThan(
            3.0,
            $elapsed,
        );
    }

    public function test_a_write_that_fails_after_an_idle_timeout_is_not_reported_as_a_timeout(): void
    {
        $server = $this->bindTlsServer((new SocketServerOptions())->setIdleTimeout(1));
        $client = PartialTlsRecordClient::start(
            $this->port,
            0.3,
        );
        $connection = $server->accept(5.0) ?? throw new RuntimeException('The client did not connect.');
        $caught = [];

        try {
            $connection->read();
        } catch (ConnectionException $e) {
            $caught[] = $e::class;
        }
        $client->stop();

        try {
            for ($i = 0; $i < 100; $i++) {
                $connection->write('data');
                usleep(1_000);
            }
        } catch (ConnectionException $e) {
            $caught[] = $e::class;
        }
        $server->close();

        self::assertSame(
            [
                IdleTimeoutException::class,
                ConnectionException::class,
            ],
            $caught,
        );
    }

    /**
     * @return array{0: ?Throwable, 1: float}
     */
    private function readWhileTheClientSendsAPartialRecord(): array
    {
        $server = null;
        $client = null;
        $start = microtime(true);

        try {
            // A short idle timeout keeps a read the stream timeout fails to bound from hanging the test.
            $server = $this->bindTlsServer((new SocketServerOptions())->setIdleTimeout(5));
            $client = PartialTlsRecordClient::start(
                $this->port,
                0.3,
            );
            $connection = $server->accept(5.0) ?? throw new RuntimeException('The client did not connect.');

            $start = microtime(true);
            $connection->read(1.0);

            return [null, microtime(true) - $start];
        } catch (Throwable $e) {
            return [$e, microtime(true) - $start];
        } finally {
            $client?->stop();
            $server?->close();
        }
    }
}
