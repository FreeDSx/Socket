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
use FreeDSx\Socket\Io\BlockingIo;
use FreeDSx\Socket\Io\EventLoopIo;
use FreeDSx\Socket\Io\IoInterface;
use FreeDSx\Socket\Socket;
use FreeDSx\Socket\SocketServerOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FreeDSx\Socket\EventLoop\RunsOnEventLoop;
use Tests\Support\FreeDSx\Socket\Tls\ServesTls;
use Tests\Support\FreeDSx\Socket\Tls\SlowReadingTlsClient;

final class PeerCertificateTest extends TestCase
{
    use RunsOnEventLoop;
    use ServesTls;

    protected function setUp(): void
    {
        $this->prepareTls();
    }

    protected function tearDown(): void
    {
        $this->removeTlsFiles();
    }

    public function test_it_gives_the_certificate_of_a_client_that_encrypts_after_it_is_accepted(): void
    {
        $server = $this->bindServerForDeferredTls(
            (new SocketServerOptions())
                ->setSslValidateCert(true)
                ->setSslCaCert($this->certFile),
        );
        $client = SlowReadingTlsClient::start(
            $this->port,
            0.0,
            $this->certFile,
            $this->keyFile,
        );
        $accepted = $server->accept(5.0);
        self::assertNotNull($accepted);
        $accepted->encrypt(true);
        $certificate = $accepted->getPeerCertificate();
        $accepted->close();
        $client->awaitBytesRead();
        $fingerprint = str_replace(
            ':',
            '',
            (string) $certificate?->getFingerprint(),
        );

        self::assertSame(
            'peer.test',
            $certificate?->getSubject()['CN'] ?? null,
        );
        self::assertSame(
            openssl_x509_fingerprint(
                (string) file_get_contents($this->certFile),
                'sha256',
            ),
            strtolower($fingerprint),
        );
    }

    public function test_a_client_does_not_get_the_certificate_that_another_one_left_on_the_listener(): void
    {
        $this->assertNoCertificateIsTakenOver(new BlockingIo());
    }

    #[DataProvider('pollerProvider')]
    public function test_a_client_on_an_event_loop_does_not_get_the_certificate_that_another_one_left_on_the_listener(
        PollerType $poller,
    ): void {
        $this->useLoop($poller);
        $this->runInLoop(function (): void {
            $this->assertNoCertificateIsTakenOver(new EventLoopIo($this->loop));
        });
    }

    public function test_a_client_accepted_with_ssl_does_not_get_the_certificate_that_another_one_left(): void
    {
        $io = new BlockingIo();
        $options = $this->options($io)->setUseSsl(true);
        $listener = $this->listenWithAnotherCertificate(
            'ssl',
            $options,
        );
        $client = $this->startClient();
        $accepted = $io->accept(
            $listener,
            5.0,
        );
        self::assertNotNull($accepted);
        $connection = $io->attach(
            $accepted,
            $options,
        );
        $certificate = $connection->getPeerCertificate();
        $connection->close(shutdown: true);
        $client->awaitBytesRead();

        self::assertNull($certificate);
    }

    private function startClient(): SlowReadingTlsClient
    {
        return SlowReadingTlsClient::start(
            $this->port,
            0.0,
        );
    }

    private function options(IoInterface $io): SocketServerOptions
    {
        return (new SocketServerOptions())
            ->setIo($io)
            ->setSslCert($this->certFile)
            ->setSslCertKey($this->keyFile);
    }

    /**
     * @return resource
     */
    private function listenWithAnotherCertificate(
        string $transport,
        SocketServerOptions $options,
    ) {
        $context = stream_context_create(['ssl' => $options->toStreamContextSslOptions()]);
        stream_context_set_option(
            $context,
            'ssl',
            'peer_certificate',
            $this->generateCertificate('another')[0],
        );
        $listener = stream_socket_server(
            $transport . '://127.0.0.1:' . $this->port,
            context: $context,
        );
        self::assertNotFalse($listener);

        return $listener;
    }

    private function assertNoCertificateIsTakenOver(IoInterface $io): void
    {
        $options = $this->options($io);
        $listener = $this->listenWithAnotherCertificate(
            'tcp',
            $options,
        );
        $client = $this->startClient();
        $accepted = stream_socket_accept(
            $listener,
            5.0,
        );
        self::assertNotFalse($accepted);

        $connection = new Socket(
            $accepted,
            $options,
        );
        $beforeTls = $connection->getPeerCertificate();
        $connection->encrypt(true);
        $afterTls = $connection->getPeerCertificate();
        $connection->close();
        $client->awaitBytesRead();

        self::assertNull($beforeTls);
        self::assertNull($afterTls);
    }
}
