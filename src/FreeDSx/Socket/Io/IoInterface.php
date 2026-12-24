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

use FreeDSx\Socket\Exception\AcceptException;
use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\SocketOptionsInterface;

/**
 * How sockets open their connections and wait on them, shared by every connection and holding no state of any one.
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
     * Readies a listener that was just bound, before the first accept on it.
     *
     * @param resource $listener
     */
    public function prepareListener($listener): void;

    /**
     * Waits up to the timeout in seconds for a client, or without limit when null, returning null when none arrives.
     *
     * @param resource $listener
     * @return resource|null
     * @throws AcceptException when a waiting client cannot be accepted.
     */
    public function accept(
        $listener,
        ?float $timeout,
    );

    /**
     * @param resource $stream
     */
    public function attach(
        $stream,
        SocketOptionsInterface $options,
    ): ConnectionIoInterface;
}
