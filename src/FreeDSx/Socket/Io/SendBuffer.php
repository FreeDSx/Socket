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

namespace FreeDSx\Socket\Io;

use Socket;

use function socket_import_stream;
use function socket_set_option;

/**
 * Holds what a connection has sent until its peer takes it.
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class SendBuffer
{
    private const LARGEST_LIMIT = 0x7FFFFFFF;

    private function __construct(private readonly Socket $socket)
    {
    }

    /**
     * Needs the sockets extension and a stream without TLS, and keeps the stream open.
     *
     * @param resource $stream
     * @return self|null Null when PHP does not give out the socket of the stream.
     */
    public static function of($stream): ?self
    {
        $socket = @socket_import_stream($stream);

        return $socket instanceof Socket
            ? new self($socket)
            : null;
    }

    /**
     * Makes room even when the peer takes nothing.
     */
    public function raiseLimit(): void
    {
        @socket_set_option(
            $this->socket,
            SOL_SOCKET,
            SO_SNDBUF,
            self::LARGEST_LIMIT,
        );
    }
}
