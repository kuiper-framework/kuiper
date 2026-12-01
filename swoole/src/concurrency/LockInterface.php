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

interface LockInterface
{
    /**
     * 获取锁.
     */
    public function lock(): bool;

    /**
     * 释放锁.
     */
    public function unlock(): bool;

    /**
     * 尝试获取锁（非阻塞）.
     *
     * @deprecated 无生产调用方，仅为兼容保留。非阻塞锁需求请自行基于
     *             lock() 的实现扩展，将在下个大版本移除。
     */
    public function trylock(): bool;
}
