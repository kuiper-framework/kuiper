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

use kuiper\swoole\SwooleHelper;

final class SwooleCounter implements CounterInterface
{
    /** @var \Swoole\Atomic */
    private $atomic;

    public function __construct(int $initialValue = 0)
    {
        SwooleHelper::requireSwoole();
        $this->atomic = new \Swoole\Atomic($initialValue);
    }

    public function add(int $value = 1): int
    {
        return $this->atomic->add($value);
    }

    /**
     * @deprecated 参见 CounterInterface::get()
     */
    public function get(): int
    {
        return $this->atomic->get();
    }

    /**
     * @deprecated 参见 CounterInterface::set()
     */
    public function set(int $value): void
    {
        $this->atomic->set($value);
    }
}
