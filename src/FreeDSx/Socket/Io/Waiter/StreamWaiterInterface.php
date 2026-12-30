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

namespace FreeDSx\Socket\Io\Waiter;

use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Exception\WaitCancelledException;

/**
 * Suspends only the current task of an event loop while a socket waits.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
interface StreamWaiterInterface
{
    /**
     * Waits until there is something to read or the connection is lost.
     *
     * @param resource $stream Only one task at a time may wait to read from it.
     * @param ?float $timeout In seconds, or null to wait without a limit.
     * @return bool false when the timeout passes or the stream is released first.
     * @throws WaitCancelledException when the task is cancelled during the wait.
     * @throws ConnectionException when it cannot wait.
     */
    public function awaitReadable(
        $stream,
        ?float $timeout,
    ): bool;

    /**
     * Waits until the stream takes data or the connection is lost.
     *
     * @param resource $stream Only one task at a time may wait to write to it.
     * @param ?float $timeout In seconds, or null to wait without a limit.
     * @return bool false when the timeout passes or the stream is released first.
     * @throws WaitCancelledException when the task is cancelled during the wait.
     * @throws ConnectionException when it cannot wait.
     */
    public function awaitWritable(
        $stream,
        ?float $timeout,
    ): bool;

    /**
     * Ends every wait on a stream that is about to close.
     *
     * @param resource $stream
     */
    public function release($stream): void;

    /**
     * Pauses only the current task and lets the others run, even for zero seconds.
     *
     * @throws WaitCancelledException when the task is cancelled during the pause.
     * @throws ConnectionException when it cannot wait.
     */
    public function pause(float $seconds): void;

    /**
     * Whether the current task has gone on for so long that it should let the others run.
     */
    public function isTurnOver(): bool;
}
