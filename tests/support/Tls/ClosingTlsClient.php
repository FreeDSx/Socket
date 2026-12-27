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

use RuntimeException;
use Tests\Support\FreeDSx\Socket\StartsProcess;

/**
 * A TLS client in its own process that closes its connection as soon as the handshake completes.
 */
final class ClosingTlsClient
{
    use StartsProcess;

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function __construct(
        private $process,
        private array $pipes,
    ) {
    }

    /**
     * Connects to the port from a new process.
     */
    public static function start(int $port): self
    {
        [$process, $pipes] = self::startProcess(
            [$port],
            [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
        );

        return new self(
            $process,
            $pipes,
        );
    }

    /**
     * Waits for the client to close its connection and exit.
     */
    public function awaitExit(): void
    {
        foreach ($this->pipes as $pipe) {
            stream_get_contents($pipe);
            fclose($pipe);
        }
        proc_close($this->process);
    }

    /**
     * Runs in the client's own process.
     */
    public static function run(int $port): void
    {
        $client = stream_socket_client(
            'ssl://127.0.0.1:' . $port,
            $errorNumber,
            $errorMessage,
            5.0,
            STREAM_CLIENT_CONNECT,
            stream_context_create([
                'ssl' => [
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                ],
            ]),
        );
        if ($client === false) {
            throw new RuntimeException('Unable to connect: ' . $errorMessage);
        }
        fclose($client);
    }
}
