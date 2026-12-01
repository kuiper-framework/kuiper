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
 * 内存计数器工厂.
 *
 * 无状态后端（进程内计数器）不区分名称；抽象方法保留 $name 是为了让
 * 有状态后端（Redis / Swoole Table）能按名称分片，实现者无需关心它。
 */
class SimpleCounterFactory extends AbstractCounterFactory
{
    protected function createInternal(string $name): Counter
    {
        return new SimpleCounter();
    }
}
