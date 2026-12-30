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

use FreeDSx\Socket\Io\EventLoopIo;
use FreeDSx\Socket\Io\Waiter\StreamWaiterInterface;

/**
 * Client-side configuration consumed by Socket.
 */
final class SocketOptions implements SocketOptionsInterface
{
    use HasSocketOptions;

    /**
     * Waits on an event loop instead of blocking the process, except to look up the address of a host.
     */
    public function setStreamWaiter(StreamWaiterInterface $waiter): self
    {
        return $this->setIo(new EventLoopIo($waiter));
    }
}
