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

namespace kuiper\resilience\retry\event;

use kuiper\resilience\retry\Retry;

/**
 * 发生了一次重试，即将等待 interval 毫秒后再次调用.
 */
class RetryOnRetry
{
    public function __construct(
        private readonly Retry $retry,
        private readonly int $numOfAttempts,
        private readonly int $interval,
        private readonly ?\Throwable $lastException,
        private readonly mixed $result,
    ) {
    }

    /**
     * 触发事件的重试器.
     */
    public function getRetry(): Retry
    {
        return $this->retry;
    }

    /**
     * 已经尝试的次数.
     */
    public function getNumOfAttempts(): int
    {
        return $this->numOfAttempts;
    }

    /**
     * 本次重试之前的等待时间，单位毫秒（已经包含随机抖动）.
     */
    public function getInterval(): int
    {
        return $this->interval;
    }

    /**
     * 最后一次异常，没有异常时为 null.
     */
    public function getLastException(): ?\Throwable
    {
        return $this->lastException;
    }

    /**
     * 上一次调用返回的结果.
     */
    public function getResult(): mixed
    {
        return $this->result;
    }
}
