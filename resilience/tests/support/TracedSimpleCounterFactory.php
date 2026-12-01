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

use kuiper\resilience\core\AbstractCounterFactory;
use kuiper\resilience\core\Counter;

/**
 * 带调用轨迹的内存计数器工厂，仅用于测试断言.
 */
class TracedSimpleCounterFactory extends AbstractCounterFactory
{
    /**
     * 已记录的动作轨迹.
     *
     * @var array<int, string>
     */
    private array $actions = [];

    protected function createInternal(string $name): Counter
    {
        return new TracedSimpleCounter($this, $name);
    }

    /**
     * 记录一条动作轨迹.
     *
     * @param string $log 轨迹内容
     */
    public function trace(string $log): void
    {
        $this->actions[] = $log;
    }

    /**
     * 返回已记录的动作轨迹.
     *
     * @return array<int, string>
     */
    public function getActions(): array
    {
        return $this->actions;
    }
}
