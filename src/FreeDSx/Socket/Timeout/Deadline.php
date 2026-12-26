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

use function max;
use function microtime;

/**
 * When something that waits in several steps must be done.
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
readonly class Deadline
{
    private function __construct(private ?float $expiresAt)
    {
    }

    /**
     * @param int $seconds Zero or less for no deadline.
     */
    public static function after(int $seconds): self
    {
        return new self($seconds > 0
            ? microtime(true) + $seconds
            : null);
    }

    /**
     * The seconds left, never below zero, or null without a deadline.
     */
    public function remaining(): ?float
    {
        return $this->expiresAt === null
            ? null
            : max(
                0.0,
                $this->expiresAt - microtime(true),
            );
    }
}
