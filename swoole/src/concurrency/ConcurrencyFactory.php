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

use kuiper\swoole\SwooleHelper;

final class ConcurrencyFactory
{
    public static function createCounter(int $initialValue = 1): CounterInterface
    {
        return SwooleHelper::isEnabled()
            ? new SwooleCounter($initialValue)
            : new FallbackCounter($initialValue);
    }

    public static function createLock(): LockInterface
    {
        // CoroutineAwareLock：协程内用 Channel 信号量（线程级 SwooleLock 在
        // 协程内持锁让出会冻结整个 worker，见类 docblock 的死锁机理），
        // 非协程路径内部转发 SwooleLock，多线程/同步语义不变
        return SwooleHelper::isEnabled()
            ? new CoroutineAwareLock()
            : new FallbackLock();
    }
}
