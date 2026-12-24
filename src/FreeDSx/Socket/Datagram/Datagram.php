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

use FreeDSx\Socket\SocketAddress;

/**
 * The data of a single datagram and who sent it.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
final readonly class Datagram
{
    public function __construct(
        private string $data,
        private ?SocketAddress $sender = null,
    ) {
    }

    public function getData(): string
    {
        return $this->data;
    }

    /**
     * The address it was sent from, or null when it is not known.
     */
    public function getSender(): ?SocketAddress
    {
        return $this->sender;
    }
}
