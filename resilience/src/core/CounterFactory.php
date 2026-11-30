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
 * 计数器工厂.
 */
interface CounterFactory
{
    /**
     * 创建（或复用）一个计数器.
     *
     * @param string $name 计数器名称
     *
     * @return Counter 计数器实例
     */
    public function create(string $name): Counter;
}
