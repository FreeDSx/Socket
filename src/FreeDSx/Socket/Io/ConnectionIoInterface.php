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

use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Exception\IdleTimeoutException;
use FreeDSx\Socket\Exception\ReadTimeoutException;
use FreeDSx\Socket\Exception\WriteTimeoutException;

/**
 * Reads, writes and encrypts a single connection.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
interface ConnectionIoInterface
{
    /**
     * Waits for bytes, returning false once the peer has closed.
     *
     * @param float|null $timeout The most seconds the read may take when shorter than the read timeout.
     * @throws IdleTimeoutException when the read makes no progress within the configured read timeout.
     * @throws ReadTimeoutException when the read does not complete within the timeout given for it.
     */
    public function read(?float $timeout): string|false;

    /**
     * Takes the bytes that are already here without waiting, or an empty string when there are none.
     */
    public function readAvailable(): string;

    /**
     * @throws WriteTimeoutException when the send makes no progress within the write timeout, or the read timeout when there is none.
     * @throws ConnectionException
     */
    public function write(string $data): void;

    /**
     * @throws ConnectionException
     */
    public function encrypt(bool $encrypt): void;

    public function isEncrypted(): bool;

    /**
     * @param bool $shutdown False closes only this process's FD copy without affecting shared socket state.
     */
    public function close(bool $shutdown): void;
}
