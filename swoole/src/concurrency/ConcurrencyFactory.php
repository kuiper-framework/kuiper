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
        return SwooleHelper::isEnabled()
            ? new SwooleLock()
            : new FallbackLock();
    }
}
