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

namespace Tests\Support\FreeDSx\Socket\Coroutine;

use Swoole\Coroutine;

trait ReadiesAnotherCoroutine
{
    /**
     * Starts a coroutine waiting on a socket of its own and makes it ready to run at the next turn given away.
     */
    private function readyAnotherCoroutine(bool &$hasRun): void
    {
        [$local, $remote] = $this->createTcpPair();
        Coroutine::create(static function () use ($local, $remote, &$hasRun): void {
            stream_set_timeout(
                $local,
                2,
            );
            fread(
                $local,
                1,
            );
            $hasRun = true;
            fclose($local);
            fclose($remote);
        });
        fwrite(
            $remote,
            'x',
        );
        self::awaitReadableWithoutYielding($local);
    }

    /**
     * @return array{0: resource, 1: resource}
     */
    private function createTcpPair(): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        if ($server === false) {
            self::fail('Failed to create a tcp server.');
        }
        $name = stream_socket_get_name(
            $server,
            false,
        );
        if ($name === false) {
            self::fail('Failed to read the tcp server address.');
        }
        $client = stream_socket_client('tcp://' . $name);
        if ($client === false) {
            fclose($server);
            self::fail('Failed to connect a tcp client.');
        }
        $accepted = stream_socket_accept($server);
        fclose($server);
        if ($accepted === false) {
            fclose($client);
            self::fail('Failed to accept a tcp client.');
        }

        return [$accepted, $client];
    }

    /**
     * Spins on a select that never waits until the stream is readable, failing after two seconds.
     *
     * @param resource $stream
     */
    private static function awaitReadableWithoutYielding($stream): void
    {
        $deadline = microtime(true) + 2.0;
        do {
            $read = [$stream];
            $write = [];
            $except = [];
            $ready = stream_select(
                $read,
                $write,
                $except,
                0,
            );
        } while ($ready !== 1 && microtime(true) < $deadline);
        if ($ready !== 1) {
            self::fail('The bytes sent never became readable.');
        }
    }
}
