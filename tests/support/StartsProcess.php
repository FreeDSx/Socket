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

namespace Tests\Support\FreeDSx\Socket;

use RuntimeException;

trait StartsProcess
{
    private const AUTOLOADER = __DIR__ . '/../../vendor/autoload.php';

    /**
     * Calls the class's run() with the given arguments in a new PHP process with the given pipes.
     *
     * @param list<int|float|string> $arguments
     * @param array<int, list<string>> $descriptors
     * @param list<string> $phpOptions
     * @return array{resource, array<int, resource>}
     */
    private static function startProcess(
        array $arguments,
        array $descriptors,
        array $phpOptions = [],
    ): array {
        $pipes = [];
        $process = proc_open(
            [
                PHP_BINARY,
                ...$phpOptions,
                '-r',
                sprintf(
                    'require %s; %s::run(%s);',
                    var_export(
                        self::AUTOLOADER,
                        true,
                    ),
                    self::class,
                    implode(
                        ', ',
                        array_map(
                            static fn(int|float|string $argument): string => var_export(
                                $argument,
                                true,
                            ),
                            $arguments,
                        ),
                    ),
                ),
            ],
            $descriptors,
            $pipes,
        );
        if (!is_resource($process) || count($pipes) !== count($descriptors)) {
            throw new RuntimeException('Unable to start the process.');
        }

        return [
            $process,
            $pipes,
        ];
    }
}
