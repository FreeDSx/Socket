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

namespace FreeDSx\Socket;

use FreeDSx\Socket\Exception\AcceptException;

/**
 * Accepts the clients that connect to an address.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
interface SocketServerInterface
{
    /**
     * Waits for a client and leaves it to be accepted.
     *
     * @param float $timeout The most seconds to wait, without limit when negative.
     * @return bool false when none arrives, the wait ends early or the server is closed.
     * @throws AcceptException when a client cannot be waited for, which a caller should back off from.
     */
    public function awaitClient(float $timeout = -1.0): bool;

    /**
     * Waits for a client, returning null when none arrives or at once when the server is closed.
     *
     * @param float $timeout The most seconds to wait, without limit when negative.
     * @throws AcceptException when a client cannot be waited for or accepted, which a caller should back off from.
     */
    public function accept(float $timeout = -1.0): ?SocketInterface;

    /**
     * Closes the server, though an accept already waiting elsewhere may go on until its timeout, or forever without one.
     *
     * @param bool $shutdown False closes only this process's FD copy without affecting shared socket state.
     */
    public function close(bool $shutdown = true): static;
}
