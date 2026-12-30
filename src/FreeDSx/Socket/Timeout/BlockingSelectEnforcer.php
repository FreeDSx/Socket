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

namespace FreeDSx\Socket\Timeout;

use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Exception\WriteTimeoutException;

use function error_clear_last;
use function error_get_last;
use function fmod;
use function fwrite;
use function max;
use function microtime;
use function min;
use function sprintf;
use function stream_set_blocking;
use function substr;

/**
 * Bounds a stalled send with a blocking stream_select loop.
 *
 * Functions that wait are left unimported, since the JIT can bind an imported one before something else may hook it (such as Swoole).
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class BlockingSelectEnforcer implements WriteTimeoutEnforcerInterface
{
    use ThrowsWriteError;

    /**
     * The longest wait select accepts on every platform, in seconds.
     */
    private const MAX_WAIT_SECONDS = 86_400.0;

    public function write(
        $stream,
        string $data,
        int $timeout,
    ): void {
        stream_set_blocking(
            $stream,
            false,
        );

        try {
            $this->writeAll(
                $stream,
                $data,
                $timeout,
            );
        } finally {
            @stream_set_blocking(
                $stream,
                true,
            );
        }
    }

    /**
     * Sends everything, failing once a whole timeout passes without any of it going out.
     *
     * @param resource $stream
     * @throws WriteTimeoutException|ConnectionException
     */
    private function writeAll(
        $stream,
        string $remaining,
        int $timeout,
    ): void {
        $deadline = microtime(true) + $timeout;
        $backoff = new PollBackoff();

        while ($remaining !== '') {
            $this->awaitWritable(
                $stream,
                $deadline,
                $timeout,
            );
            $left = $this->writeRemaining(
                $stream,
                $remaining,
            );
            if ($left !== $remaining) {
                $remaining = $left;
                $deadline = microtime(true) + $timeout;
                $backoff->reset();

                continue;
            }
            if (microtime(true) >= $deadline) {
                $this->throwTimedOut($timeout);
            }
            usleep($backoff->next());
        }
    }

    /**
     * Waits for room to write until the deadline, going straight to the write when a select cannot watch the stream.
     *
     * @param resource $stream
     * @throws WriteTimeoutException
     */
    private function awaitWritable(
        $stream,
        float $deadline,
        int $timeout,
    ): void {
        $seconds = min(
            max(
                0.0,
                $deadline - microtime(true),
            ),
            self::MAX_WAIT_SECONDS,
        );
        $read = [];
        $write = [$stream];
        $except = [];
        $ready = @stream_select(
            $read,
            $write,
            $except,
            (int) $seconds,
            (int) (fmod(
                $seconds,
                1.0,
            ) * 1_000_000),
        );

        // The write itself decides whether the socket is still usable.
        if ($ready === 0 && microtime(true) >= $deadline) {
            $this->throwTimedOut($timeout);
        }
    }

    /**
     * Writes what it can of what is left, returning what still has to go out.
     *
     * @param resource $stream
     * @throws ConnectionException
     */
    private function writeRemaining(
        $stream,
        string $remaining,
    ): string {
        error_clear_last();
        $written = @fwrite(
            $stream,
            $remaining,
        );

        // A TLS write to a closed peer sends nothing and leaves an error, where a full buffer leaves none.
        if ($written === false || ($written === 0 && error_get_last() !== null)) {
            $this->throwWriteError();
        }

        return substr(
            $remaining,
            $written,
        );
    }

    private function throwTimedOut(int $timeout): never
    {
        throw new WriteTimeoutException(sprintf(
            'The write operation timed out after %d seconds.',
            $timeout,
        ));
    }
}
