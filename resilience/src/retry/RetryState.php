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

namespace kuiper\resilience\retry;

/**
 * 单次重试调用的执行状态.
 *
 * 每次 `Retry::decorate()` 产生的闭包独立持有一个实例，
 * 避免把重试计数放在 Retry 实例上——Swoole 协程并发复用同一
 * Retry 实例时，共享计数会互相污染。
 *
 * @internal 由 RetryImpl 内部使用
 */
final class RetryState
{
    /**
     * 已经尝试的次数（首次调用前为 0）.
     */
    public int $numOfAttempts = 0;

    /**
     * 最后一次遇到的异常.
     */
    public ?\Throwable $lastException = null;
}
