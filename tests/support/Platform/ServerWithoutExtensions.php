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

namespace Tests\Support\FreeDSx\Socket\Platform;

use FreeDSx\EventLoop\EventLoop;
use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Io\EventLoopIo;
use FreeDSx\Socket\Io\Waiter\EventLoopWaiter;
use FreeDSx\Socket\SocketServer;
use FreeDSx\Socket\SocketServerOptions;
use Tests\Support\FreeDSx\Socket\StartsProcess;

/**
 * A server on an event loop in its own process that loads no extension from the PHP configuration.
 */
final class ServerWithoutExtensions
{
    use StartsProcess;

    public const STARTED = 'started';

    /**
     * Tries to start the server and returns the reason when it refuses to.
     */
    public static function start(int $port): string
    {
        [$process, $pipes] = self::startProcess(
            [$port],
            [1 => ['pipe', 'w']],
            ['-n'],
        );
        $result = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        return $result;
    }

    /**
     * Runs in the new process.
     */
    public static function run(int $port): void
    {
        $io = new EventLoopIo(new EventLoopWaiter(EventLoop::create()));
        $options = (new SocketServerOptions())->setIo($io);

        try {
            SocketServer::bindTcp(
                '127.0.0.1',
                $port,
                $options,
            );
            echo self::STARTED;
        } catch (ConnectionException $e) {
            echo $e->getMessage();
        }
    }
}
