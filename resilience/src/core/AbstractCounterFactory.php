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

namespace kuiper\resilience\core;

/**
 * 计数器工厂基类：按名称缓存计数器实例，避免重复创建.
 */
abstract class AbstractCounterFactory implements CounterFactory
{
    /**
     * @var array<string, Counter>
     */
    private array $counters = [];

    /**
     * {@inheritDoc}
     */
    public function create(string $name): Counter
    {
        if (!isset($this->counters[$name])) {
            $this->counters[$name] = $this->createInternal($name);
        }

        return $this->counters[$name];
    }

    /**
     * 创建具体的计数器实现.
     *
     * @param string $name 计数器名称
     *
     * @return Counter 计数器实例
     */
    abstract protected function createInternal(string $name): Counter;
}
