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

namespace Tests\Support\FreeDSx\Socket\Platform;

trait RequiresWindows
{
    private function requireWindows(string $reason): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped($reason);
        }
    }
}
