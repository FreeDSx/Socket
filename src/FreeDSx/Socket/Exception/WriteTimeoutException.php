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

namespace FreeDSx\Socket\Exception;

/**
 * Thrown when a write blocks longer than the write timeout, or the read timeout when there is none.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
final class WriteTimeoutException extends ConnectionException
{
}
