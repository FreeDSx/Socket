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

namespace FreeDSx\Socket\Io\Waiter;

use FreeDSx\EventLoop\EventLoop;
use FreeDSx\EventLoop\Exception\EventLoopException;
use FreeDSx\EventLoop\Exception\StreamReleasedException;
use FreeDSx\Socket\Exception\ConnectionException;

use function sprintf;

/**
 * Waits on the event loop of the FreeDSx libraries.
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
readonly class EventLoopWaiter implements StreamWaiterInterface
{
    public function __construct(private EventLoop $loop)
    {
    }

    public function awaitReadable(
        $stream,
        ?float $timeout,
    ): bool {
        try {
            return $this->loop->awaitReadable(
                $stream,
                $timeout,
            );
        } catch (StreamReleasedException) {
            return false;
        } catch (EventLoopException $e) {
            self::throwUnableToWait($e);
        }
    }

    public function awaitWritable(
        $stream,
        ?float $timeout,
    ): bool {
        try {
            return $this->loop->awaitWritable(
                $stream,
                $timeout,
            );
        } catch (StreamReleasedException) {
            return false;
        } catch (EventLoopException $e) {
            self::throwUnableToWait($e);
        }
    }

    public function release($stream): void
    {
        $this->loop->release($stream);
    }

    public function pause(float $seconds): void
    {
        try {
            $this->loop->sleep($seconds);
        } catch (EventLoopException $e) {
            // A signal handler cannot wait, but it can go on without letting others run.
            if ($seconds > 0.0) {
                self::throwUnableToWait($e);
            }
        }
    }

    public function isTurnOver(): bool
    {
        return $this->loop->isTurnOver();
    }

    /**
     * @throws ConnectionException
     */
    private static function throwUnableToWait(EventLoopException $e): never
    {
        throw new ConnectionException(
            sprintf(
                'Unable to wait on the socket. %s',
                $e->getMessage(),
            ),
            previous: $e,
        );
    }
}
