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

namespace kuiper\resilience\tests\support;

use kuiper\resilience\core\SimpleCounter;

/**
 * 带调用轨迹的内存计数器，仅用于测试断言.
 */
class TracedSimpleCounter extends SimpleCounter
{
    /**
     * @param TracedSimpleCounterFactory $factory 轨迹记录工厂
     * @param string                     $name    计数器名称
     */
    public function __construct(private readonly TracedSimpleCounterFactory $factory, private readonly string $name)
    {
    }

    public function increment(int $value = 1): int
    {
        $this->factory->trace(implode("\t", [$this->name, __METHOD__, $value]));

        return parent::increment($value);
    }

    public function get(): int
    {
        $this->factory->trace(implode("\t", [$this->name, __METHOD__]));

        return parent::get();
    }

    public function set(int $value): void
    {
        $this->factory->trace(implode("\t", [$this->name, __METHOD__, $value]));
        parent::set($value);
    }

    public function decrement(int $value = 1): int
    {
        $this->factory->trace(implode("\t", [$this->name, __METHOD__, $value]));

        return parent::decrement($value);
    }
}
