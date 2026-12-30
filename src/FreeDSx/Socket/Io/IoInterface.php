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

namespace FreeDSx\Socket\Io;

use FreeDSx\Socket\Datagram\Datagram;
use FreeDSx\Socket\Exception\AcceptException;
use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\SocketOptionsInterface;

/**
 * How sockets open their connections and wait on them, shared by every connection and holding no state of any one.
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
interface IoInterface
{
    /**
     * @param resource $context
     * @return resource
     * @throws ConnectionException
     */
    public function connect(
        string $host,
        SocketOptionsInterface $options,
        $context,
    );

    /**
     * Readies a listener that was just bound, before the first accept or receive on it.
     *
     * @param resource $listener
     * @throws ConnectionException when it cannot serve a listener with these options.
     */
    public function prepareListener(
        $listener,
        SocketOptionsInterface $options,
    ): void;

    /**
     * Waits up to the timeout in seconds for a client, or without limit when null, and leaves it to be accepted.
     *
     * @param resource $listener
     * @return bool false when none arrives or the wait ends early.
     * @throws AcceptException when it cannot wait on the listener.
     */
    public function awaitClient(
        $listener,
        ?float $timeout,
    ): bool;

    /**
     * Waits up to the timeout in seconds for a client, or without limit when null, returning null when none arrives.
     *
     * @param resource $listener
     * @return resource|null
     * @throws AcceptException when a waiting client cannot be accepted or it cannot wait on the listener.
     */
    public function accept(
        $listener,
        ?float $timeout,
    );

    /**
     * Waits for a datagram as an accept does for a client, returning null when none arrives or the wait ends early.
     *
     * @param resource $listener
     * @param positive-int $length The most bytes to take, which has to fit the longest datagram expected.
     * @throws AcceptException when it cannot wait on the listener.
     */
    public function receive(
        $listener,
        ?float $timeout,
        int $length,
    ): ?Datagram;

    /**
     * @param resource $listener
     * @param bool $shutdown False closes only this process's FD copy without affecting shared socket state.
     */
    public function closeListener(
        $listener,
        bool $shutdown,
    ): void;

    /**
     * @param resource $stream
     */
    public function attach(
        $stream,
        SocketOptionsInterface $options,
    ): ConnectionIoInterface;
}
