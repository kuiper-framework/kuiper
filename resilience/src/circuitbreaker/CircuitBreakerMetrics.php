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

namespace kuiper\resilience\circuitbreaker;

/**
 * 熔断器度量指标接口.
 */
interface CircuitBreakerMetrics
{
    /**
     * 比率无法计算时的标记值：采样调用数未达最小调用次数时
     * getFailureRate() / getSlowCallRate() 返回它.
     */
    public const RATE_NOT_AVAILABLE = -1.0;

    /**
     * 返回当前失败率（百分比）.
     * 当采样调用数小于最小调用次数时返回 {@see self::RATE_NOT_AVAILABLE}.
     *
     * @return float 失败率百分比
     */
    public function getFailureRate(): float;

    /**
     * 返回当前慢调用率（百分比）.
     * 当采样调用数小于最小调用次数时返回 {@see self::RATE_NOT_AVAILABLE}.
     *
     * @return float 慢调用率百分比
     */
    public function getSlowCallRate(): float;

    /**
     * 返回当前慢调用总数.
     *
     * @return int 慢调用总数
     */
    public function getNumberOfSlowCalls(): int;

    /**
     * 返回当前成功的慢调用数量.
     *
     * @return int 成功的慢调用数量
     */
    public function getNumberOfSlowSuccessfulCalls(): int;

    /**
     * 返回当前失败的慢调用数量.
     *
     * @return int 失败的慢调用数量
     */
    public function getNumberOfSlowFailedCalls(): int;

    /**
     * 返回当前滑动窗口中缓冲的调用总数.
     *
     * @return int 缓冲的调用总数
     */
    public function getNumberOfBufferedCalls(): int;

    /**
     * 返回当前滑动窗口中缓冲的失败调用数.
     *
     * @return int 缓冲的失败调用数
     */
    public function getNumberOfFailedCalls(): int;

    /**
     * 返回当前被拒绝的调用数量.
     *
     * OPEN 与 FORCED_OPEN 状态下被拒绝的调用计入主指标（即
     * {@see CircuitBreaker::getMetrics()} 返回的实例）；HALF_OPEN 状态下
     * 配额耗尽的拒绝计入独立的半开指标，不会出现在主指标中。CLOSED 状态
     * 不产生拒绝，计数值不增长。
     *
     * @return int 被拒绝的调用数量
     */
    public function getNumberOfNotPermittedCalls(): int;

    /**
     * 返回当前滑动窗口中缓冲的成功调用数.
     *
     * @return int 缓冲的成功调用数
     */
    public function getNumberOfSuccessfulCalls(): int;

    /**
     * 重置度量指标.
     */
    public function reset(): void;

    /**
     * 记录一次被拒绝的调用.
     */
    public function onCallNotPermitted(): void;

    /**
     * 记录一次成功调用并检查阈值.
     *
     * @param int $duration 本次调用耗时（毫秒）
     *
     * @return Result 阈值检查结果
     */
    public function onSuccess(int $duration): Result;

    /**
     * 记录一次失败调用并检查阈值.
     *
     * @param int $duration 本次调用耗时（毫秒）
     *
     * @return Result 阈值检查结果
     */
    public function onError(int $duration): Result;
}
