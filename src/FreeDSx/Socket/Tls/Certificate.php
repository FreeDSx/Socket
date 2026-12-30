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

namespace FreeDSx\Socket\Tls;

use OpenSSLCertificate;

use function base64_decode;
use function hash;
use function implode;
use function is_string;
use function openssl_x509_export;
use function str_replace;
use function str_split;
use function strtoupper;

/**
 * An abstraction over a peer X.509 certificate that keeps the OpenSSL extension type from consumers.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
final readonly class Certificate
{
    private function __construct(
        private string $encoded,
    ) {
    }

    /**
     * The given peer certificate, or null when OpenSSL cannot export it.
     */
    public static function fromX509(OpenSSLCertificate $certificate): ?self
    {
        $encoded = self::encode($certificate);

        return $encoded === null
            ? null
            : new self($encoded);
    }

    /**
     * The certificate as its DER encoded bytes.
     */
    public function getEncoded(): string
    {
        return $this->encoded;
    }

    /**
     * The SHA-256 fingerprint as OpenSSL prints it, in upper case hex with a colon between each byte.
     */
    public function getFingerprint(): string
    {
        $digest = hash(
            'sha256',
            $this->encoded,
        );

        return implode(
            ':',
            str_split(
                strtoupper($digest),
                2,
            ),
        );
    }

    private static function encode(OpenSSLCertificate $certificate): ?string
    {
        if (!openssl_x509_export($certificate, $pem) || !is_string($pem)) {
            return null;
        }

        $base64 = str_replace(
            [
                '-----BEGIN CERTIFICATE-----',
                '-----END CERTIFICATE-----',
            ],
            '',
            $pem,
        );
        $encoded = base64_decode(
            $base64,
            true,
        );

        return $encoded === false
            ? null
            : $encoded;
    }
}
