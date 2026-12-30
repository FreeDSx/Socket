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

namespace Tests\Support\FreeDSx\Socket\Tls;

use FreeDSx\Socket\Socket;
use FreeDSx\Socket\SocketServer;
use FreeDSx\Socket\SocketServerOptions;
use Tests\Support\FreeDSx\Socket\FindsFreePort;

trait ServesTls
{
    use FindsFreePort;
    use GeneratesCertificates;

    private int $port = 0;

    private string $certFile = '';

    private string $keyFile = '';

    /**
     * @var list<string>
     */
    private array $tlsFiles = [];

    /**
     * Picks a free port and writes a fresh certificate and key, skipping without the openssl extension.
     */
    private function prepareTls(): void
    {
        if (!extension_loaded('openssl')) {
            self::markTestSkipped('The openssl extension is required.');
        }
        $this->port = self::freePort();
        [$this->certFile, $this->keyFile] = $this->writeCertificate('peer.test');
    }

    /**
     * @return array{string, string} The files of the certificate and its key.
     */
    private function writeCertificate(string $commonName): array
    {
        [$certificate, $key] = $this->generateCertificate($commonName);
        $certFile = $this->tempFile();
        $keyFile = $this->tempFile();
        openssl_x509_export_to_file(
            $certificate,
            $certFile,
        );
        openssl_pkey_export_to_file(
            $key,
            $keyFile,
        );

        return [$certFile, $keyFile];
    }

    private function removeTlsFiles(): void
    {
        foreach ($this->tlsFiles as $file) {
            @unlink($file);
        }
    }

    /**
     * Listens with TLS on the prepared port under the given options.
     */
    private function bindTlsServer(SocketServerOptions $options): SocketServer
    {
        return $this->bindServerForDeferredTls($options->setUseSsl(true));
    }

    /**
     * Listens on the prepared port holding the certificate, for a handshake started once a client is accepted.
     */
    private function bindServerForDeferredTls(SocketServerOptions $options): SocketServer
    {
        return SocketServer::bindTcp(
            '127.0.0.1',
            $this->port,
            $options
                ->setSslCert($this->certFile)
                ->setSslCertKey($this->keyFile),
        );
    }

    /**
     * The common name in the certificate of the peer, or null when it has none.
     */
    private static function commonNameOf(Socket $socket): ?string
    {
        $certificate = $socket->getPeerCertificate();
        if ($certificate === null) {
            return null;
        }

        $parsed = openssl_x509_parse(
            "-----BEGIN CERTIFICATE-----\n"
            . chunk_split(
                base64_encode($certificate->getEncoded()),
                64,
                "\n",
            )
            . "-----END CERTIFICATE-----\n",
        );
        $subject = $parsed['subject'] ?? null;
        $name = is_array($subject)
            ? ($subject['CN'] ?? null)
            : null;

        return is_string($name)
            ? $name
            : null;
    }

    private function tempFile(): string
    {
        $file = tempnam(
            sys_get_temp_dir(),
            'freedsx_socket_',
        );
        if ($file === false) {
            self::fail('Unable to create a temporary file.');
        }

        $this->tlsFiles[] = $file;

        return $file;
    }
}
