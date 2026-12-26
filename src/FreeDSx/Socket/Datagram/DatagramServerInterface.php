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

namespace FreeDSx\Socket\Datagram;

use FreeDSx\Socket\Exception\ConnectionException;

/**
 * Receives the datagrams sent to an address.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
interface DatagramServerInterface
{
    /**
     * Waits for a datagram, returning null when none arrives or the wait ends early, which it can do even without a signal.
     *
     * @param float $timeout The most seconds to wait, without limit when negative.
     * @throws ConnectionException when the server is closed or cannot be waited on.
     */
    public function receive(float $timeout = -1.0): ?Datagram;

    /**
     * Closes the server, though a receive already waiting elsewhere may go on until its timeout, or forever without one.
     *
     * @param bool $shutdown False closes only this process's FD copy without affecting shared socket state.
     */
    public function close(bool $shutdown = true): static;
}
