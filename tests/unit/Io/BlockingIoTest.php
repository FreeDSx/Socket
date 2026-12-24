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

use FreeDSx\Socket\Io\BlockingIo;
use FreeDSx\Socket\SocketOptions;
use FreeDSx\Socket\Timeout\WriteTimeoutEnforcerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class BlockingIoTest extends TestCase
{
    private WriteTimeoutEnforcerInterface&MockObject $enforcer;

    private BlockingIo $subject;

    protected function setUp(): void
    {
        $this->enforcer = $this->createMock(WriteTimeoutEnforcerInterface::class);
        $this->subject = new BlockingIo($this->enforcer);
    }

    public function test_a_timed_write_goes_through_the_given_enforcer(): void
    {
        $stream = self::openStream();

        $this->enforcer
            ->expects(self::once())
            ->method('write')
            ->with(
                $stream,
                'data',
                7,
            );

        $this->subject
            ->attach(
                $stream,
                (new SocketOptions())->setTimeoutWrite(7),
            )
            ->write('data');
    }

    public function test_a_write_without_a_timeout_does_not_use_the_enforcer(): void
    {
        $this->enforcer
            ->expects(self::never())
            ->method('write');

        $this->subject
            ->attach(
                self::openStream(),
                new SocketOptions(),
            )
            ->write('data');
    }

    /**
     * @return resource
     */
    private static function openStream()
    {
        $stream = fopen(
            'php://memory',
            'r+',
        );
        if ($stream === false) {
            self::fail('Unable to open a stream.');
        }

        return $stream;
    }
}
