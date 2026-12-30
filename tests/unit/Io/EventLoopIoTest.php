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

namespace Tests\Unit\FreeDSx\Socket\Io;

use FreeDSx\Socket\Exception\AcceptException;
use FreeDSx\Socket\Io\EventLoopIo;
use FreeDSx\Socket\Io\Waiter\StreamWaiterInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class EventLoopIoTest extends TestCase
{
    private StreamWaiterInterface&Stub $waiter;

    private EventLoopIo $subject;

    protected function setUp(): void
    {
        $this->waiter = $this->createStub(StreamWaiterInterface::class);
        $this->waiter
            ->method('isTurnOver')
            ->willReturn(true);
        $this->subject = new EventLoopIo($this->waiter);
    }

    public function test_clients_that_other_processes_take_first_are_not_a_failure(): void
    {
        $this->waiter
            ->method('awaitReadable')
            ->willReturn(
                true,
                true,
                false,
            );

        self::assertNull($this->subject->accept(
            self::listenWithoutClients(),
            1.0,
        ));
    }

    public function test_a_listener_that_only_seems_to_have_a_client_is_a_failure(): void
    {
        $this->waiter
            ->method('awaitReadable')
            ->willReturn(...array_fill(
                0,
                50,
                true,
            ));

        $this->expectException(AcceptException::class);

        $this->subject->accept(
            self::listenWithoutClients(),
            1.0,
        );
    }

    /**
     * @return resource
     */
    private static function listenWithoutClients()
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);

        return $listener;
    }
}
