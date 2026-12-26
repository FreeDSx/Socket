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

use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Exception\IdleTimeoutException;
use FreeDSx\Socket\Exception\ReadTimeoutException;
use FreeDSx\Socket\Exception\WriteTimeoutException;
use FreeDSx\Socket\Tls\Certificate;

/**
 * One end of a connection.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
interface SocketInterface
{
    /**
     * Waits for bytes, returning false once the peer has closed.
     *
     * @param float|null $timeout The most seconds the read may take when shorter than the read timeout.
     * @throws ConnectionException when the socket is not connected or cannot be waited on.
     * @throws IdleTimeoutException when the read makes no progress within the configured read timeout.
     * @throws ReadTimeoutException when the read does not complete within the timeout given for it.
     */
    public function read(?float $timeout = null): string|false;

    /**
     * Takes the bytes that are already here without waiting, or an empty string when there are none.
     *
     * @throws ConnectionException when the socket is not connected.
     */
    public function readAvailable(): string;

    /**
     * @throws ConnectionException
     * @throws WriteTimeoutException
     */
    public function write(string $data): static;

    /**
     * Enable/Disable encryption on the TCP connection stream.
     *
     * @throws ConnectionException
     */
    public function encrypt(bool $encrypt): static;

    public function isConnected(): bool;

    public function isEncrypted(): bool;

    /**
     * The address of the other end, or null when it is not known (such as for a socket pair).
     */
    public function getPeerAddress(): ?SocketAddress;

    /**
     * The peer's verified TLS certificate, if one was presented during the handshake.
     */
    public function getPeerCertificate(): ?Certificate;

    /**
     * @param bool $shutdown False closes only this process's FD copy without affecting shared socket state.
     */
    public function close(bool $shutdown = true): static;
}
