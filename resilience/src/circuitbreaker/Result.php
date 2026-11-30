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
 * 阈值检查结果.
 */
enum Result
{
    /**
     * 所有指标都在阈值以下.
     */
    case BELOW_THRESHOLDS;

    /**
     * 失败率超过阈值.
     */
    case FAILURE_RATE_ABOVE_THRESHOLDS;

    /**
     * 慢调用率超过阈值.
     */
    case SLOW_CALL_RATE_ABOVE_THRESHOLDS;

    /**
     * 失败率与慢调用率同时超过阈值.
     */
    case ABOVE_THRESHOLDS;

    /**
     * 采样数量未达到最小调用次数阈值，无法计算比率.
     */
    case BELOW_MINIMUM_CALLS_THRESHOLD;

    /**
     * 是否超过了阈值.
     */
    public static function hasExceededThresholds(Result $result): bool
    {
        return in_array($result, [self::ABOVE_THRESHOLDS, self::FAILURE_RATE_ABOVE_THRESHOLDS, self::SLOW_CALL_RATE_ABOVE_THRESHOLDS], true);
    }

    /**
     * 是否失败率超过了阈值.
     */
    public static function hasFailureRateExceededThreshold(Result $result): bool
    {
        return in_array($result, [self::ABOVE_THRESHOLDS, self::FAILURE_RATE_ABOVE_THRESHOLDS], true);
    }

    /**
     * 是否慢调用率超过了阈值.
     */
    public static function hasSlowCallRateExceededThreshold(Result $result): bool
    {
        return in_array($result, [self::ABOVE_THRESHOLDS, self::SLOW_CALL_RATE_ABOVE_THRESHOLDS], true);
    }
}
