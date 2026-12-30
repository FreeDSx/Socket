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
 * Thrown when the task that waits on a socket is cancelled while the connection itself may be fine.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
final class WaitCancelledException extends ConnectionException
{
}
