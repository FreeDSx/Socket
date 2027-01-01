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

namespace FreeDSx\Socket;

use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Io\ErrorCapture;

use function function_exists;
use function socket_export_stream;
use function socket_getsockname;
use function socket_import_stream;
use function socket_wsaprotocol_info_export;
use function socket_wsaprotocol_info_import;
use function socket_wsaprotocol_info_release;
use function sprintf;

/**
 * A socket that one other process may open, for Windows where a process cannot inherit it.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class SharedSocket
{
    private bool $isReleased = false;

    private function __construct(private readonly string $id)
    {
    }

    /**
     * @param resource $stream
     * @throws ConnectionException when the socket cannot be shared, such as on another system than Windows.
     */
    public static function forProcess(
        int $processId,
        $stream,
    ): self {
        self::throwIfUnsupported();

        $errors = new ErrorCapture();
        $socket = $errors->run(
            'socket_import_stream',
            static fn() => socket_import_stream($stream),
        );
        $id = $socket === false
            ? false
            : $errors->run(
                'socket_wsaprotocol_info_export',
                static fn() => socket_wsaprotocol_info_export(
                    $socket,
                    $processId,
                ),
            );
        if ($id === false) {
            throw new ConnectionException(sprintf(
                'Unable to share a socket with another process: %s',
                $errors->message(),
            ));
        }

        return new self($id);
    }

    /**
     * @return resource
     * @throws ConnectionException when it is no longer shared, or was shared with another process.
     */
    public static function open(string $id)
    {
        self::throwIfUnsupported();

        $errors = new ErrorCapture();
        $socket = $errors->run(
            'socket_wsaprotocol_info_import',
            static fn() => socket_wsaprotocol_info_import($id),
        );
        // PHP does not notice a socket that was shared with another process.
        $isUsable = $socket !== false && $errors->run(
            'socket_getsockname',
            static fn() => socket_getsockname(
                $socket,
                $address,
            ),
        );
        $stream = $isUsable
            ? $errors->run(
                'socket_export_stream',
                static fn() => socket_export_stream($socket),
            )
            : false;
        if ($stream === false) {
            throw new ConnectionException(sprintf(
                'Unable to open a socket shared by another process: %s',
                $errors->message(),
            ));
        }

        return $stream;
    }

    /**
     * What the other process needs to open it.
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Ends the sharing for a process that has not opened the socket yet.
     */
    public function release(): void
    {
        if ($this->isReleased) {
            return;
        }

        $this->isReleased = true;
        socket_wsaprotocol_info_release($this->id);
    }

    /**
     * PHP can crash at its end while a socket is still shared.
     */
    public function __destruct()
    {
        $this->release();
    }

    /**
     * @throws ConnectionException
     */
    private static function throwIfUnsupported(): void
    {
        if (!function_exists('socket_wsaprotocol_info_export')) {
            throw new ConnectionException(
                'Sharing a socket with another process needs Windows and the sockets extension.',
            );
        }
    }
}
