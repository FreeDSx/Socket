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

use FreeDSx\Socket\Socket;
use FreeDSx\Socket\SocketOptions;
use PHPUnit\Framework\TestCase;

final class PlainWriteTest extends TestCase
{
    private const LARGE_WRITE = 8 * 1024 * 1024;

    /**
     * Connects to the address it is given, waits before it reads, and prints how much it got until the server closed.
     */
    private const LATE_READER = <<<'PHP'
        $client = stream_socket_client('tcp://' . $argv[1]);
        sleep(1);
        echo strlen(stream_get_contents($client));
        PHP;

    public function test_a_write_with_neither_a_write_nor_a_read_timeout_waits_for_a_peer_that_reads_late(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $reader = proc_open(
            [
                PHP_BINARY,
                '-r',
                self::LATE_READER,
                '--',
                (string) stream_socket_get_name(
                    $server,
                    false,
                ),
            ],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($reader);
        $accepted = stream_socket_accept(
            $server,
            5.0,
        );
        self::assertIsResource($accepted);
        $subject = new Socket(
            $accepted,
            (new SocketOptions())->setTimeoutRead(0),
        );

        $subject->write(str_repeat(
            'x',
            self::LARGE_WRITE,
        ));
        $subject->close();
        $read = (int) stream_get_contents($pipes[1]);
        proc_close($reader);

        self::assertSame(
            self::LARGE_WRITE,
            $read,
        );
    }
}
