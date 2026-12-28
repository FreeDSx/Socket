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

use FreeDSx\Socket\SocketServerOptions;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\FreeDSx\Socket\Coroutine\ReadiesAnotherCoroutine;
use Tests\Support\FreeDSx\Socket\Coroutine\RunsInCoroutine;
use Tests\Support\FreeDSx\Socket\Limits\BoundsRunawaySpins;
use Tests\Support\FreeDSx\Socket\Limits\HoldsDescriptorsPastSelect;
use Tests\Support\FreeDSx\Socket\Platform\RequiresNonWindows;
use Tests\Support\FreeDSx\Socket\Tls\RecordSendingTlsClient;
use Tests\Support\FreeDSx\Socket\Tls\ServesTls;
use Throwable;

final class TlsReadTest extends TestCase
{
    use BoundsRunawaySpins;
    use HoldsDescriptorsPastSelect;
    use ReadiesAnotherCoroutine;
    use RequiresNonWindows;
    use RunsInCoroutine;
    use ServesTls;

    private const RECORD_SIZE = 8192;

    private const SMALLER_BUFFER_SIZE = 5000;

    protected function setUp(): void
    {
        $this->prepareTls();
    }

    protected function tearDown(): void
    {
        $this->removeTlsFiles();
    }

    public function test_a_tls_read_of_bytes_php_already_holds_takes_nothing_more_from_the_socket(): void
    {
        $server = $this->bindServerForDeferredTls((new SocketServerOptions())
            ->setBufferSize(self::SMALLER_BUFFER_SIZE)
            ->setIdleTimeout(5));
        $client = RecordSendingTlsClient::start(
            $this->port,
            2,
            self::RECORD_SIZE,
        );

        try {
            $connection = $server->accept(5.0) ?? throw new RuntimeException('The client did not connect.');
            $connection->encrypt(true);
            $client->awaitSent();
            $connection->read();

            self::assertSame(
                str_repeat(
                    'x',
                    self::RECORD_SIZE - self::SMALLER_BUFFER_SIZE,
                ),
                $connection->read(),
            );
        } finally {
            $client->stop();
            $server->close();
        }
    }

    public function test_a_read_from_a_tls_client_that_was_cut_off_shows_the_application_no_warning(): void
    {
        self::assertSame(
            [false, []],
            $this->readAfterTheClientIsCutOff(),
        );
    }

    #[RunInSeparateProcess]
    public function test_a_read_past_what_select_can_watch_from_a_cut_off_tls_client_shows_no_warning(): void
    {
        $this->requireNonWindows('Windows select has no descriptor number limit.');
        $this->boundARunawaySpin();
        $held = $this->holdDescriptorsPastSelect();

        try {
            $outcome = $this->readAfterTheClientIsCutOff();
        } finally {
            $this->releaseDescriptors($held);
        }

        self::assertSame(
            [false, []],
            $outcome,
        );
    }

    public function test_the_second_tls_read_in_a_row_that_does_not_wait_gives_other_coroutines_a_turn(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('The swoole extension is required.');
        }
        $outcome = null;
        $caught = null;

        $this->runInCoroutine(function () use (&$outcome, &$caught): void {
            $server = null;
            $client = null;

            try {
                $server = $this->bindServerForDeferredTls((new SocketServerOptions())
                    ->setSslCapturePeerCert(false)
                    ->setIdleTimeout(5));
                $client = RecordSendingTlsClient::start(
                    $this->port,
                    3,
                    self::RECORD_SIZE,
                );
                $connection = $server->accept(5.0) ?? throw new RuntimeException('The client did not connect.');
                $connection->encrypt(true);
                $client->awaitSent();

                $connection->read();
                $first = false;
                $this->readyAnotherCoroutine($first);
                $connection->read();
                $firstRanDuringTheSecondRead = $first;
                $second = false;
                $this->readyAnotherCoroutine($second);
                $connection->read();

                $outcome = [
                    $firstRanDuringTheSecondRead,
                    $second,
                ];
            } catch (Throwable $e) {
                $caught = $e;
            } finally {
                $client?->stop();
                $server?->close();
            }
        });

        self::assertNull($caught);
        self::assertSame(
            [
                true,
                false,
            ],
            $outcome,
        );
    }

    /**
     * @return array{string|false, list<string>} What the read returned and the warnings the application saw.
     */
    private function readAfterTheClientIsCutOff(): array
    {
        $server = $this->bindServerForDeferredTls((new SocketServerOptions())->setIdleTimeout(5));
        $client = RecordSendingTlsClient::start(
            $this->port,
            0,
            self::RECORD_SIZE,
        );

        try {
            $connection = $server->accept(5.0) ?? throw new RuntimeException('The client did not connect.');
            $connection->encrypt(true);
            $client->awaitSent();
            // Data the client never reads turns its end into a reset.
            $connection->write('unread');
        } finally {
            $client->kill();
        }

        // The test runner hides warnings by lowering the level.
        $reporting = error_reporting(E_ALL);
        $warnings = [];
        set_error_handler(static function (
            int $level,
            string $message,
        ) use (&$warnings): bool {
            if ((error_reporting() & $level) !== 0) {
                $warnings[] = $message;
            }

            return true;
        });

        try {
            return [
                $connection->read(),
                $warnings,
            ];
        } finally {
            restore_error_handler();
            error_reporting($reporting);
            $server->close();
        }
    }
}
