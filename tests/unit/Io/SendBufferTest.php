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

namespace Tests\Unit\FreeDSx\Socket\Io;

use FreeDSx\Socket\Io\SendBuffer;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\Support\FreeDSx\Socket\FindsFreePort;
use Tests\Support\FreeDSx\Socket\Limits\FillsSendBuffer;

#[RequiresPhpExtension('sockets')]
final class SendBufferTest extends TestCase
{
    use FillsSendBuffer;
    use FindsFreePort;

    public function test_a_full_connection_has_room_again_once_the_limit_is_raised(): void
    {
        [$stream, $peer] = self::connect();
        $subject = SendBuffer::of($stream);
        self::fillSendBuffer($stream);

        $subject?->raiseLimit();

        self::assertTrue(self::hasRoomToSend($stream));
    }

    public function test_a_stream_without_a_socket_has_no_send_buffer(): void
    {
        $stream = fopen(
            'php://memory',
            'r+',
        );
        self::assertIsResource($stream);

        self::assertNull(SendBuffer::of($stream));
    }

    /**
     * Linux raises the limit by itself unless one is set.
     *
     * @return array{resource, resource}
     */
    private static function connect(): array
    {
        $address = 'tcp://127.0.0.1:' . self::freePort();
        $listener = stream_socket_server($address);
        self::assertIsResource($listener);
        $peer = stream_socket_client($address);
        self::assertIsResource($peer);
        $stream = stream_socket_accept($listener);
        self::assertIsResource($stream);

        stream_set_blocking(
            $stream,
            false,
        );
        $socket = socket_import_stream($stream);
        self::assertNotFalse($socket);
        socket_set_option(
            $socket,
            SOL_SOCKET,
            SO_SNDBUF,
            8_192,
        );

        return [$stream, $peer];
    }
}
