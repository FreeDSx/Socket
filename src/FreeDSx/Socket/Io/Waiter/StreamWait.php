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

use Closure;

/**
 * A single wait that ends the first time any of its callbacks is called.
 *
 * @internal
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class StreamWait
{
    /**
     * @var (Closure(bool): void)|null
     */
    private ?Closure $resume = null;

    /**
     * @var list<Closure(): void>
     */
    private array $cancels = [];

    /**
     * @param Closure(bool): void $resume
     */
    public function start(Closure $resume): void
    {
        $this->resume = $resume;
    }

    /**
     * @param Closure(): void $cancel Takes back a callback that would end this wait.
     */
    public function addCancel(Closure $cancel): void
    {
        $this->cancels[] = $cancel;
    }

    /**
     * Takes back every callback without resuming the task.
     */
    public function cancelCallbacks(): void
    {
        $cancels = $this->cancels;
        $this->cancels = [];

        foreach ($cancels as $cancel) {
            $cancel();
        }
    }

    public function end(bool $isReady): void
    {
        $resume = $this->resume;
        $this->resume = null;
        $this->cancelCallbacks();

        if ($resume !== null) {
            $resume($isReady);
        }
    }
}
