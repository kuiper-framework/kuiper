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

use Swoole\Atomic;

/**
 * 基于 Swoole 原子变量的计数器工厂.
 *
 * 需要 Swoole 扩展，未安装时构造会抛出 {@see \RuntimeException}。
 */
class SwooleAtomicCounterFactory extends AbstractCounterFactory
{
    public function __construct()
    {
        if (!class_exists(Atomic::class)) {
            throw new \RuntimeException('Swoole extension is required to use '.self::class);
        }
    }

    protected function createInternal(string $name): Counter
    {
        return new SwooleAtomicCounter();
    }
}
