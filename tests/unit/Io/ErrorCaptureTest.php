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

use FreeDSx\Socket\Io\ErrorCapture;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ErrorCaptureTest extends TestCase
{
    private ErrorCapture $subject;

    protected function setUp(): void
    {
        $this->subject = new ErrorCapture();
    }

    public function test_it_keeps_the_error_of_the_function(): void
    {
        $result = $this->subject->run(
            'hex2bin',
            static fn() => hex2bin('abc'),
        );

        self::assertFalse($result);
        self::assertStringContainsString(
            'hex2bin(): ',
            $this->subject->message(),
        );
    }

    public function test_it_forgets_the_error_of_an_earlier_run(): void
    {
        $this->subject->run(
            'hex2bin',
            static fn() => hex2bin('abc'),
        );
        $this->subject->run(
            'hex2bin',
            static fn() => hex2bin('abcd'),
        );

        self::assertSame(
            '',
            $this->subject->message(),
        );
    }

    public function test_it_leaves_other_errors_to_php(): void
    {
        error_clear_last();
        $this->subject->run(
            'fwrite',
            static fn() => @hex2bin('abc'),
        );

        self::assertSame(
            '',
            $this->subject->message(),
        );
        self::assertStringContainsString(
            'hex2bin(): ',
            error_get_last()['message'] ?? '',
        );
    }

    public function test_it_puts_back_the_error_handler_when_the_call_throws(): void
    {
        $handled = '';
        set_error_handler(static function (
            int $level,
            string $message,
        ) use (&$handled): bool {
            $handled = $message;

            return true;
        });

        try {
            $this->subject->run(
                'hex2bin',
                static fn() => throw new RuntimeException('failed'),
            );
        } catch (RuntimeException) {
            trigger_error(
                'later',
                E_USER_WARNING,
            );
        } finally {
            restore_error_handler();
        }

        self::assertSame(
            'later',
            $handled,
        );
    }
}
