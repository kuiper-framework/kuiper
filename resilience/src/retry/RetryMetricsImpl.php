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

use kuiper\resilience\core\Counter;

/**
 * 重试统计指标的默认实现.
 *
 * 持有计数器（而非数值快照），getNumberOf* 实时读取当前值；
 * 可以被 {@see RetryImpl} 缓存并作为稳定实例返回。
 */
class RetryMetricsImpl implements RetryMetrics
{
    public function __construct(
        private readonly Counter $succeededAfterRetry,
        private readonly Counter $succeededWithoutRetry,
        private readonly Counter $failedAfterRetry,
        private readonly Counter $failedWithoutRetry,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function getNumberOfSuccessfulCallsWithoutRetryAttempt(): int
    {
        return $this->succeededWithoutRetry->get();
    }

    /**
     * {@inheritDoc}
     */
    public function getNumberOfFailedCallsWithoutRetryAttempt(): int
    {
        return $this->failedWithoutRetry->get();
    }

    /**
     * {@inheritDoc}
     */
    public function getNumberOfSuccessfulCallsWithRetryAttempt(): int
    {
        return $this->succeededAfterRetry->get();
    }

    /**
     * {@inheritDoc}
     */
    public function getNumberOfFailedCallsWithRetryAttempt(): int
    {
        return $this->failedAfterRetry->get();
    }
}
