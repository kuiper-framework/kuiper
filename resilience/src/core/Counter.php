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
 * 计数器抽象.
 *
 * 滑动窗口的统计量（调用次数、失败次数、耗时等）都通过计数器累加，
 * 以便替换成 Swoole Table / Redis 等跨进程共享的实现。
 */
interface Counter
{
    /**
     * 获取当前值.
     */
    public function get(): int;

    /**
     * 设置当前值.
     *
     * @param int $value 新的值
     */
    public function set(int $value): void;

    /**
     * 自增并返回自增后的值.
     *
     * @param int $value 自增步长
     *
     * @return int 自增后的值
     */
    public function increment(int $value = 1): int;

    /**
     * 自减并返回自减后的值.
     *
     * @param int $value 自减步长
     *
     * @return int 自减后的值
     */
    public function decrement(int $value = 1): int;
}
