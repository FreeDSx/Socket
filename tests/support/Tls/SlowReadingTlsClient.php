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
 * A TLS client in its own process that waits after its handshake, then reads until the server closes.
 */
final class SlowReadingTlsClient
{
    use StartsProcess;

    /**
     * @param resource $process
     * @param resource $output
     */
    private function __construct(
        private $process,
        private $output,
    ) {
    }

    /**
     * Connects to the port from a new process that waits the given number of seconds before it reads.
     */
    public static function start(
        int $port,
        float $delay,
        string $certFile = '',
        string $keyFile = '',
        bool $mayBeRefused = false,
    ): self {
        [$process, $pipes] = self::startProcess(
            [
                $port,
                $delay,
                $certFile,
                $keyFile,
            ],
            [1 => ['pipe', 'w']],
            $mayBeRefused
                ? ['-d', 'display_errors=0', '-d', 'log_errors=0']
                : [],
        );

        return new self(
            $process,
            $pipes[1],
        );
    }

    /**
     * Waits for the client to finish and returns the number of bytes it read.
     */
    public function awaitBytesRead(): int
    {
        $output = (string) stream_get_contents($this->output);
        fclose($this->output);
        proc_close($this->process);

        return (int) $output;
    }

    /**
     * Runs in the client's own process.
     */
    public static function run(
        int $port,
        float $delay,
        string $certFile,
        string $keyFile,
    ): void {
        $certificate = $certFile === ''
            ? []
            : [
                'local_cert' => $certFile,
                'local_pk' => $keyFile,
            ];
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
                    ...$certificate,
                ],
            ]),
        );
        if ($client === false) {
            throw new RuntimeException('Unable to connect: ' . $errorMessage);
        }
        usleep((int) ($delay * 1_000_000));

        $length = 0;
        while (!feof($client)) {
            $length += strlen((string) fread(
                $client,
                65536,
            ));
        }
        fwrite(
            STDOUT,
            (string) $length,
        );
    }
}
