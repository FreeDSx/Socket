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

use function is_array;
use function stream_context_get_options;
use function stream_context_set_option;

/**
 * Reads the certificate of a handshake from the context that all connections of a listener share.
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class PeerCertificate
{
    /**
     * Removes what the handshake of another connection left behind.
     *
     * @param resource $stream
     */
    public static function forget($stream): void
    {
        stream_context_set_option(
            $stream,
            'ssl',
            'peer_certificate',
            null,
        );
    }

    /**
     * Has to be called before another connection can start a handshake.
     *
     * @param resource $stream
     */
    public static function captured($stream): ?Certificate
    {
        $ssl = stream_context_get_options($stream)['ssl'] ?? null;
        $certificate = is_array($ssl)
            ? ($ssl['peer_certificate'] ?? null)
            : null;

        return $certificate instanceof OpenSSLCertificate
            ? Certificate::fromX509($certificate)
            : null;
    }
}
