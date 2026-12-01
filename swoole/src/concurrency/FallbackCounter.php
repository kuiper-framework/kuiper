<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\swoole\concurrency;

final class FallbackCounter implements CounterInterface
{
    private int $value = 0;

    public function __construct(int $initialValue = 0)
    {
        $this->value = $initialValue;
    }

    public function add(int $value = 1): int
    {
        $this->value += $value;

        return $this->value;
    }

    /**
     * @deprecated 参见 CounterInterface::get()
     */
    public function get(): int
    {
        return $this->value;
    }

    /**
     * @deprecated 参见 CounterInterface::set()
     */
    public function set(int $value): void
    {
        $this->value = $value;
    }
}
