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

use FreeDSx\Socket\SocketServer;
use FreeDSx\Socket\SocketServerOptions;
use Tests\Unit\FreeDSx\Socket\GeneratesCertificates;

trait ServesTls
{
    use GeneratesCertificates;

    private int $port = 0;

    private string $certFile = '';

    private string $keyFile = '';

    /**
     * Picks a free port and writes a fresh certificate and key, skipping without the openssl extension.
     */
    private function prepareTls(): void
    {
        if (!extension_loaded('openssl')) {
            self::markTestSkipped('The openssl extension is required.');
        }
        $this->port = self::freePort();
        [$certificate, $key] = $this->generateCertificate();
        $this->certFile = $this->tempFile();
        $this->keyFile = $this->tempFile();
        openssl_x509_export_to_file(
            $certificate,
            $this->certFile,
        );
        openssl_pkey_export_to_file(
            $key,
            $this->keyFile,
        );
    }

    private function removeTlsFiles(): void
    {
        foreach ([$this->certFile, $this->keyFile] as $file) {
            if ($file !== '') {
                @unlink($file);
            }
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

    private function tempFile(): string
    {
        $file = tempnam(
            sys_get_temp_dir(),
            'freedsx_socket_',
        );
        if ($file === false) {
            self::fail('Unable to create a temporary file.');
        }

        return $file;
    }

    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            self::fail('Unable to find a free port.');
        }
        $name = stream_socket_get_name(
            $probe,
            false,
        );
        fclose($probe);
        if ($name === false) {
            self::fail('Unable to read the free port.');
        }

        return (int) substr(
            $name,
            (int) strrpos(
                $name,
                ':',
            ) + 1,
        );
    }
}
