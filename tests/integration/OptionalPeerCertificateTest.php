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
use FreeDSx\Socket\Socket;
use FreeDSx\Socket\SocketOptions;
use FreeDSx\Socket\SocketServer;
use FreeDSx\Socket\SocketServerOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FreeDSx\Socket\EventLoop\ConnectsSockets;
use Tests\Support\FreeDSx\Socket\Tls\ServesTls;
use Tests\Support\FreeDSx\Socket\Tls\SlowReadingTlsClient;

final class OptionalPeerCertificateTest extends TestCase
{
    use ConnectsSockets;
    use ServesTls;

    private const EXPIRED_CERT = __DIR__ . '/../resources/expired.crt';

    private const EXPIRED_KEY = __DIR__ . '/../resources/expired.key';

    private const NOT_VALID = 'certificate verify failed';

    private const NOT_SENT = 'Could not get peer certificate';

    private const REPLY = 'reply';

    /**
     * @var array<string, array{string, string}> The files of each client's certificate and key.
     */
    private array $clients = [];

    private string $trusted = '';

    protected function setUp(): void
    {
        $this->prepareTls();
        $this->clients = [
            'alice' => $this->writeCertificate('alice'),
            'bob' => $this->writeCertificate('bob'),
            'untrusted' => $this->writeCertificate('untrusted'),
            'expired' => [self::EXPIRED_CERT, self::EXPIRED_KEY],
            'none' => ['', ''],
        ];
        $this->trusted = $this->tempFile();
        file_put_contents(
            $this->trusted,
            file_get_contents($this->clients['alice'][0])
                . file_get_contents($this->clients['bob'][0])
                . file_get_contents(self::EXPIRED_CERT),
        );
    }

    protected function tearDown(): void
    {
        $this->removeTlsFiles();
    }

    /**
     * @return array<string, array{int}>
     */
    public static function tlsVersionProvider(): array
    {
        return [
            'TLS 1.2' => [STREAM_CRYPTO_METHOD_TLSv1_2_SERVER],
            'TLS 1.3' => [STREAM_CRYPTO_METHOD_TLSv1_3_SERVER],
        ];
    }

    /**
     * @return iterable<string, array{PollerType, int}>
     */
    public static function pollerAndTlsVersionProvider(): iterable
    {
        foreach (self::pollerProvider() as $poller => [$type]) {
            foreach (self::tlsVersionProvider() as $version => [$method]) {
                yield "{$poller}, {$version}" => [$type, $method];
            }
        }
    }

    #[DataProvider('tlsVersionProvider')]
    public function test_a_client_is_answered_unless_it_sends_a_certificate_that_is_not_valid(int $cryptoMethod): void
    {
        $server = $this->bindServerForDeferredTls($this->optional(
            new SocketServerOptions(),
            $cryptoMethod,
        ));
        $outcomes = [];

        foreach (['alice', 'none', 'untrusted', 'expired', 'bob'] as $name) {
            $outcomes[$name] = $this->outcomeOfProcess(
                $server,
                $name,
            );
        }

        self::assertSame(
            [
                'alice' => ['alice', self::REPLY],
                'none' => ['no certificate', self::REPLY],
                'untrusted' => [self::NOT_VALID, ''],
                'expired' => [self::NOT_VALID, ''],
                'bob' => ['bob', self::REPLY],
            ],
            $outcomes,
        );
    }

    #[DataProvider('pollerAndTlsVersionProvider')]
    public function test_clients_that_shake_hands_together_on_an_event_loop_each_get_their_own_outcome(
        PollerType $poller,
        int $cryptoMethod,
    ): void {
        $this->useLoop($poller);
        $this->runInLoop(function () use ($cryptoMethod): void {
            $server = $this->bindServerForDeferredTls($this->optional(
                $this->serverOptions(),
                $cryptoMethod,
            ));
            $clients = [];
            $outcomes = [];
            $handshakes = new TaskGroup($this->loop);

            foreach (['untrusted', 'none', 'alice', 'expired', 'bob'] as $name) {
                [$accepted, $client] = $this->connectTo(
                    $server,
                    $this->optionsOf($name),
                );
                // A client that is dropped closes its connection before the server is done.
                $clients[] = $client;
                $handshakes->spawn(static fn() => self::catchFrom(static fn() => $client->encrypt(true)));
                $handshakes->spawn(static function () use ($accepted, $name, &$outcomes): void {
                    $outcomes[$name] = self::outcomeOf($accepted);
                });
            }
            self::assertTrue($handshakes->wait(self::WAIT_SECONDS));
            foreach ($clients as $client) {
                $client->close();
            }

            ksort($outcomes);
            self::assertSame(
                [
                    'alice' => 'alice',
                    'bob' => 'bob',
                    'expired' => self::NOT_VALID,
                    'none' => 'no certificate',
                    'untrusted' => self::NOT_VALID,
                ],
                $outcomes,
            );
        });
    }

    #[DataProvider('pollerAndTlsVersionProvider')]
    public function test_a_client_without_a_certificate_can_send_and_receive_on_an_event_loop(
        PollerType $poller,
        int $cryptoMethod,
    ): void {
        $this->useLoop($poller);
        $this->runInLoop(function () use ($cryptoMethod): void {
            $server = $this->bindServerForDeferredTls($this->optional(
                $this->serverOptions(),
                $cryptoMethod,
            ));
            [$accepted, $client] = $this->connectTo(
                $server,
                $this->optionsOf('none'),
            );
            $this->encryptPair(
                $accepted,
                $client,
            );
            $client->write('request');
            $accepted->write(self::REPLY);

            self::assertSame(
                ['request', self::REPLY],
                [$accepted->read(), $client->read()],
            );
        });
    }

    public function test_a_client_without_a_certificate_is_answered_by_a_server_that_encrypts_while_accepting(): void
    {
        $server = $this->bindTlsServer($this->optional(new SocketServerOptions()));
        $client = $this->startClient('none');
        $accepted = $server->accept(5.0);
        self::assertNotNull($accepted);
        $accepted->write(self::REPLY);
        $accepted->close();

        self::assertSame(
            strlen(self::REPLY),
            $client->awaitBytesRead(),
        );
    }

    public function test_a_missing_certificate_is_refused_unless_it_is_made_optional(): void
    {
        $server = $this->bindServerForDeferredTls(
            $this->optional(new SocketServerOptions())->setSslRequirePeerCert(true),
        );

        self::assertSame(
            [self::NOT_SENT, ''],
            $this->outcomeOfProcess(
                $server,
                'none',
            ),
        );
    }

    private function optional(
        SocketServerOptions $options,
        int $cryptoMethod = STREAM_CRYPTO_METHOD_TLSv1_3_SERVER,
    ): SocketServerOptions {
        return $options
            ->setSslValidateCert(true)
            ->setSslRequirePeerCert(false)
            ->setSslCaCert($this->trusted)
            ->setSslCryptoMethod($cryptoMethod);
    }

    private function optionsOf(string $name): SocketOptions
    {
        [$certificate, $key] = $this->clients[$name];
        $options = $this->clientOptions()->setPort($this->port);

        return $certificate === ''
            ? $options
            : $options
                ->setSslCert($certificate)
                ->setSslCertKey($key);
    }

    private function startClient(
        string $name,
        bool $mayBeRefused = false,
    ): SlowReadingTlsClient {
        [$certificate, $key] = $this->clients[$name];

        return SlowReadingTlsClient::start(
            $this->port,
            0.0,
            $certificate,
            $key,
            $mayBeRefused,
        );
    }

    /**
     * @return array{string, string} The outcome of the handshake and what the client received.
     */
    private function outcomeOfProcess(
        SocketServer $server,
        string $name,
    ): array {
        $client = $this->startClient(
            $name,
            mayBeRefused: true,
        );
        $accepted = $server->accept(5.0);
        self::assertNotNull($accepted);
        $outcome = self::outcomeOf($accepted);
        if ($accepted->isEncrypted()) {
            $accepted->write(self::REPLY);
        }
        $accepted->close();

        return [
            $outcome,
            substr(
                self::REPLY,
                0,
                $client->awaitBytesRead(),
            ),
        ];
    }

    private static function outcomeOf(Socket $accepted): string
    {
        try {
            $accepted->encrypt(true);
        } catch (ConnectionException $e) {
            return self::reasonOf($e);
        }
        $name = $accepted->getPeerCertificate()?->getSubject()['CN'] ?? 'no certificate';

        return is_string($name)
            ? $name
            : 'several names';
    }

    private static function reasonOf(ConnectionException $e): string
    {
        foreach ([self::NOT_VALID, self::NOT_SENT] as $reason) {
            if (str_contains($e->getMessage(), $reason)) {
                return $reason;
            }
        }

        return $e->getMessage();
    }
}
