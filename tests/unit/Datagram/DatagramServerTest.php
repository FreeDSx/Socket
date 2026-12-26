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

namespace Tests\Unit\FreeDSx\Socket\Datagram;

use FreeDSx\Socket\Datagram\Datagram;
use FreeDSx\Socket\Datagram\DatagramServer;
use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Io\IoInterface;
use FreeDSx\Socket\SocketAddress;
use FreeDSx\Socket\SocketServerOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Tests\Support\FreeDSx\Socket\Coroutine\RunsInCoroutine;
use Tests\Support\FreeDSx\Socket\Limits\ExhaustsDescriptors;
use Tests\Support\FreeDSx\Socket\Limits\HoldsDescriptorsPastSelect;
use Tests\Support\FreeDSx\Socket\Platform\RequiresNonWindows;

final class DatagramServerTest extends TestCase
{
    use ExhaustsDescriptors;
    use HoldsDescriptorsPastSelect;
    use RequiresNonWindows;
    use RunsInCoroutine;

    private const WAIT = 5.0;

    /**
     * Above the 8192 bytes that streams read by default, and within what macOS lets a datagram carry.
     */
    private const LARGE_DATAGRAM = 9000;

    private ?DatagramServer $subject = null;

    protected function tearDown(): void
    {
        $this->subject?->close();
    }

    #[DataProvider('loopbackAddresses')]
    public function test_it_should_receive_the_data_and_the_address_of_its_sender(string $ip): void
    {
        $address = self::freeAddress($ip);
        $server = $this->bindServer($address);
        $client = self::connectClient($address);
        fwrite(
            $client,
            'foo',
        );

        $datagram = $server->receive(self::WAIT);

        self::assertSame(
            'foo',
            $datagram?->getData(),
        );
        self::assertSame(
            stream_socket_get_name(
                $client,
                false,
            ),
            $datagram->getSender()?->toString(),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function loopbackAddresses(): array
    {
        return [
            'IPv4' => ['127.0.0.1'],
            'IPv6' => ['[::1]'],
        ];
    }

    public function test_it_should_receive_each_datagram_on_its_own(): void
    {
        $address = self::freeAddress();
        $server = $this->bindServer($address);
        $client = self::connectClient($address);
        fwrite(
            $client,
            'foo',
        );
        fwrite(
            $client,
            'bar',
        );

        self::assertSame(
            [
                'foo',
                'bar',
            ],
            [
                $server->receive(self::WAIT)?->getData(),
                $server->receive(self::WAIT)?->getData(),
            ],
        );
    }

    public function test_it_should_receive_a_large_datagram_whole(): void
    {
        $data = str_repeat(
            'x',
            self::LARGE_DATAGRAM,
        );
        $address = self::freeAddress();
        $server = $this->bindServer($address);
        fwrite(
            self::connectClient($address),
            $data,
        );

        self::assertSame(
            $data,
            $server->receive(self::WAIT)?->getData(),
        );
    }

    public function test_it_should_receive_an_empty_datagram(): void
    {
        $address = self::freeAddress();
        $server = $this->bindServer($address);
        stream_socket_sendto(
            self::connectClient($address),
            '',
        );

        self::assertSame(
            '',
            $server->receive(self::WAIT)?->getData(),
        );
    }

    public function test_it_should_wait_out_the_timeout_when_no_datagram_arrives(): void
    {
        $server = $this->bindServer(self::freeAddress());
        $start = microtime(true);

        self::assertNull($server->receive(0.2));
        self::assertGreaterThanOrEqual(
            0.15,
            microtime(true) - $start,
        );
    }

    public function test_a_signal_ends_a_receive_that_has_no_timeout(): void
    {
        $this->requireSignals();

        self::assertSame(
            [
                null,
                1,
            ],
            $this->receiveWhileSignalled(),
        );
    }

    #[RunInSeparateProcess]
    public function test_one_signal_stops_a_receive_loop_past_what_select_can_watch(): void
    {
        $this->requireSignals();
        $held = $this->holdDescriptorsPastSelect();

        try {
            self::assertSame(
                [
                    null,
                    1,
                ],
                $this->receiveWhileSignalled(),
            );
        } finally {
            $this->releaseDescriptors($held);
        }
    }

    #[RunInSeparateProcess]
    public function test_a_long_receive_ends_early_past_what_select_can_watch(): void
    {
        $this->requireNonWindows('Windows select has no descriptor number limit.');
        $held = $this->holdDescriptorsPastSelect();
        $server = $this->bindServer(self::freeAddress());
        $start = microtime(true);

        try {
            self::assertNull($server->receive(6.0));
            self::assertLessThan(
                5.0,
                microtime(true) - $start,
            );
        } finally {
            $this->releaseDescriptors($held);
        }
    }

    #[RunInSeparateProcess]
    public function test_it_should_receive_the_first_datagram_without_a_free_descriptor(): void
    {
        $this->requireDescriptorLimits();
        $address = self::freeAddress();
        $server = $this->bindServer($address);
        fwrite(
            self::connectClient($address),
            'foo',
        );

        $datagram = $this->withoutFreeDescriptors(static fn (): ?Datagram => $server->receive(self::WAIT));

        self::assertInstanceOf(
            Datagram::class,
            $datagram,
        );
        self::assertSame(
            'foo',
            $datagram->getData(),
        );
    }

    #[RunInSeparateProcess]
    public function test_it_should_receive_past_what_select_can_watch(): void
    {
        $this->requireNonWindows('Windows select has no descriptor number limit.');
        $held = $this->holdDescriptorsPastSelect();
        $address = self::freeAddress();
        $server = $this->bindServer($address);
        $start = microtime(true);

        try {
            self::assertNull($server->receive(0.2));
            self::assertGreaterThanOrEqual(
                0.15,
                microtime(true) - $start,
            );
            fwrite(
                self::connectClient($address),
                'foo',
            );
            self::assertSame(
                'foo',
                $server->receive(self::WAIT)?->getData(),
            );
        } finally {
            $this->releaseDescriptors($held);
        }
    }

    #[RunInSeparateProcess]
    public function test_other_coroutines_run_while_a_receive_waits(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('The swoole extension is required.');
        }
        $received = null;
        $address = self::freeAddress();

        $this->runInCoroutine(function () use ($address, &$received): void {
            $server = $this->bindServer($address);
            Coroutine::create(static function () use ($address): void {
                Coroutine::sleep(0.05);
                fwrite(
                    self::connectClient($address),
                    'foo',
                );
            });
            $received = $server->receive(self::WAIT)?->getData();
        });

        self::assertSame(
            'foo',
            $received,
        );
    }

    public function test_it_should_receive_and_close_through_the_configured_io(): void
    {
        $datagram = new Datagram(
            'foo',
            SocketAddress::tryFromName('127.0.0.1:162'),
        );
        $io = $this->createMock(IoInterface::class);
        $io->expects(self::once())
            ->method('prepareListener');
        $io->expects(self::once())
            ->method('receive')
            ->with(
                self::isResource(),
                2.5,
            )
            ->willReturn($datagram);
        $io->expects(self::once())
            ->method('closeListener')
            ->with(
                self::isResource(),
                false,
            );
        $server = $this->bindServer(
            self::freeAddress(),
            (new SocketServerOptions())->setIo($io),
        );

        self::assertSame(
            $datagram,
            $server->receive(2.5),
        );
        $server->close(shutdown: false);
    }

    public function test_it_should_throw_when_receiving_once_it_is_closed(): void
    {
        $server = $this->bindServer(self::freeAddress());
        $server->close();

        $this->expectException(ConnectionException::class);

        $server->receive(self::WAIT);
    }

    public function test_it_should_throw_when_it_cannot_bind(): void
    {
        $this->expectException(ConnectionException::class);

        DatagramServer::bind(
            '1.2.3.4',
            1162,
        );
    }

    private function requireSignals(): void
    {
        if (!function_exists('pcntl_async_signals')) {
            self::markTestSkipped('The pcntl extension is required to deliver a signal mid-receive.');
        }
    }

    /**
     * Receives without a timeout until a signal arrives, with a second signal sending a datagram if the first is missed.
     *
     * @return array{?string, int} The data received and how many signals it took.
     */
    private function receiveWhileSignalled(): array
    {
        $address = self::freeAddress();
        $server = $this->bindServer($address);
        $handled = 0;
        $client = self::connectClient($address);
        pcntl_async_signals(true);
        pcntl_signal(
            SIGALRM,
            static function () use (&$handled, $client): void {
                $handled++;
                if ($handled > 1) {
                    fwrite(
                        $client,
                        'late',
                    );
                }
                pcntl_alarm(4);
            },
        );
        pcntl_alarm(1);

        try {
            do {
                $datagram = $server->receive();
            } while ($handled === 0);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(
                SIGALRM,
                SIG_DFL,
            );
        }

        return [
            $datagram?->getData(),
            $handled,
        ];
    }

    private function bindServer(
        string $address,
        SocketServerOptions $options = new SocketServerOptions(),
    ): DatagramServer {
        $separator = (int) strrpos(
            $address,
            ':',
        );
        $this->subject = DatagramServer::bind(
            substr(
                $address,
                0,
                $separator,
            ),
            (int) substr(
                $address,
                $separator + 1,
            ),
            $options,
        );

        return $this->subject;
    }

    /**
     * @return resource
     */
    private static function connectClient(string $address)
    {
        $client = stream_socket_client('udp://' . $address);

        if ($client === false) {
            self::fail('Unable to open a client.');
        }

        return $client;
    }

    private static function freeAddress(string $ip = '127.0.0.1'): string
    {
        $probe = @stream_socket_server(
            "udp://{$ip}:0",
            $errorNumber,
            $errorMessage,
            STREAM_SERVER_BIND,
        );
        if ($probe === false) {
            self::markTestSkipped("Unable to bind to {$ip}.");
        }
        $name = stream_socket_get_name(
            $probe,
            false,
        );
        fclose($probe);
        if ($name === false) {
            self::fail('Unable to read the free port.');
        }

        return $name;
    }
}
