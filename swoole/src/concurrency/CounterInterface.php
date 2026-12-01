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

interface CounterInterface
{
    /**
     * 增加计数器并返回新值.
     */
    public function add(int $value = 1): int;

    /**
     * 获取当前值.
     *
     * @deprecated 无生产调用方，仅为兼容保留，将在下个大版本移除
     */
    public function get(): int;

    /**
     * 设置计数器值.
     *
     * @deprecated 无生产调用方，仅为兼容保留，将在下个大版本移除
     */
    public function set(int $value): void;
}
