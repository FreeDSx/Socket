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

use Closure;

use function restore_error_handler;
use function set_error_handler;
use function str_starts_with;

/**
 * Keeps the error of a PHP function even when an error handler of the application hides it.
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class ErrorCapture
{
    private string $message = '';

    /**
     * @template T
     * @param string $function The only function whose errors are kept.
     * @param Closure(): T $call
     * @return T
     */
    public function run(
        string $function,
        Closure $call,
    ): mixed {
        $this->message = '';
        set_error_handler(function (
            int $level,
            string $message,
        ) use ($function): bool {
            // Errors of a signal handler are left to PHP.
            if (!str_starts_with($message, $function . '(')) {
                return false;
            }
            $this->message = $message;

            return true;
        });

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The error of the last run, or an empty string when there was none.
     */
    public function message(): string
    {
        return $this->message;
    }
}
