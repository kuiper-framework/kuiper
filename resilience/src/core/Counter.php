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

    /**
     * 原子地消费配额：当前值 >= $n 时减去 $n 并返回 true，否则不变并返回 false.
     *
     * 判断与递减必须作为一个原子操作完成（跨进程共享后端如 Redis /
     * Swoole 共享内存上，"先 get 再 decrement" 之间存在协程切换，
     * 会让配额被多扣成负数，半开状态因此卡死）。
     *
     * @param int $n 消费步长
     */
    public function tryConsume(int $n = 1): bool;
}
