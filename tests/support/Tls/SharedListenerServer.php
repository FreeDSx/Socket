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

use FreeDSx\Socket\SocketServer;
use FreeDSx\Socket\SocketServerOptions;
use RuntimeException;
use Tests\Support\FreeDSx\Socket\StartsProcess;

/**
 * A process that opens a listener shared with it, then sends its process ID to two clients over TLS.
 */
final class SharedListenerServer
{
    use StartsProcess;

    /**
     * @param resource $process
     * @param resource $input
     */
    private function __construct(
        private $process,
        private $input,
        public readonly int $processId,
    ) {
    }

    public static function start(
        string $certFile,
        string $keyFile,
    ): self {
        [$process, $pipes] = self::startProcess(
            [
                $certFile,
                $keyFile,
            ],
            [
                ['pipe', 'r'],
            ],
        );

        return new self(
            $process,
            $pipes[0],
            proc_get_status($process)['pid'],
        );
    }

    public function handOver(string $sharedId): void
    {
        fwrite(
            $this->input,
            $sharedId . PHP_EOL,
        );
    }

    public function awaitExit(): int
    {
        return proc_close($this->process);
    }

    /**
     * Runs in the server's own process.
     */
    public static function run(
        string $certFile,
        string $keyFile,
    ): void {
        $server = SocketServer::fromShared(
            trim((string) fgets(STDIN)),
            (new SocketServerOptions())
                ->setSslCert($certFile)
                ->setSslCertKey($keyFile),
        );

        for ($served = 0; $served < 2; $served++) {
            $client = $server->accept(10.0) ?? throw new RuntimeException('No client connected.');
            $client->encrypt(true);
            $client->write((string) getmypid());
            $client->close();
        }
    }
}
