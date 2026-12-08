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
use Throwable;

final class TlsWriteTest extends TestCase
{
    use BoundsRunawaySpins;
    use ServesTls;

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
                8 * 1024 * 1024,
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
}
