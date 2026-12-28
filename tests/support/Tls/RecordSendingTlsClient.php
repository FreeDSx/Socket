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
 * A TLS client in its own process that sends a number of records as soon as its handshake completes.
 */
final class RecordSendingTlsClient
{
    use StartsProcess;

    private const SENT = 'sent';

    /**
     * @param resource $process
     * @param resource $input
     * @param resource $output
     */
    private function __construct(
        private $process,
        private $input,
        private $output,
    ) {
    }

    /**
     * Connects to the port from a new process that sends the given number of records of the given size.
     */
    public static function start(
        int $port,
        int $records,
        int $recordSize,
    ): self {
        [$process, $pipes] = self::startProcess(
            [
                $port,
                $records,
                $recordSize,
            ],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
            ],
        );

        return new self(
            $process,
            $pipes[0],
            $pipes[1],
        );
    }

    /**
     * Waits until the client has written all of its records.
     */
    public function awaitSent(): void
    {
        while (($line = fgets($this->output)) !== false) {
            if (trim($line) === self::SENT) {
                return;
            }
        }

        throw new RuntimeException('The client did not send its records.');
    }

    /**
     * Ends the client without letting it say goodbye on its connection.
     */
    public function kill(): void
    {
        proc_terminate(
            $this->process,
            9,
        );
        $this->stop();
    }

    /**
     * Ends the client by closing the input it holds its connection open on.
     */
    public function stop(): void
    {
        fclose($this->input);
        fclose($this->output);
        proc_close($this->process);
    }

    /**
     * Runs in the client's own process.
     */
    public static function run(
        int $port,
        int $records,
        int $recordSize,
    ): void {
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

        for ($i = 0; $i < $records; $i++) {
            fwrite(
                $client,
                str_repeat(
                    'x',
                    $recordSize,
                ),
            );
        }
        fwrite(
            STDOUT,
            self::SENT . PHP_EOL,
        );
        fgets(STDIN);
    }
}
