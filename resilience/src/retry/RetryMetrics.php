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
 * 重试统计指标.
 *
 * 四个象限分别表示：首次即成功、首次即失败（不重试）、重试后成功、重试后仍然失败。
 */
interface RetryMetrics
{
    /**
     * 返回没有发生重试就成功的调用次数.
     *
     * @return int 没有发生重试就成功的调用次数
     */
    public function getNumberOfSuccessfulCallsWithoutRetryAttempt(): int;

    /**
     * 返回没有发生重试就失败的调用次数.
     *
     * @return int 没有发生重试就失败的调用次数
     */
    public function getNumberOfFailedCallsWithoutRetryAttempt(): int;

    /**
     * 返回重试之后成功的调用次数.
     *
     * @return int 重试之后成功的调用次数
     */
    public function getNumberOfSuccessfulCallsWithRetryAttempt(): int;

    /**
     * 返回重试之后依然失败的调用次数.
     *
     * @return int 重试之后依然失败的调用次数
     */
    public function getNumberOfFailedCallsWithRetryAttempt(): int;
}
