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

use kuiper\resilience\core\ResilienceException;

/**
 * 重试配置.
 *
 * 等待间隔的计算流程：
 *
 * 1. 如果设置了 {@see self::getIntervalFunction()}，由它计算基础间隔；
 *    否则使用固定的 {@see self::getWaitDuration()}。
 * 2. 基础间隔被 {@see self::getMaxInterval()} 截断。
 * 3. 在 [1 - jitter, 1 + jitter] 的随机因子上做缩放，避免多个客户端同步重试形成重试风暴。
 *
 * @see RetryConfigBuilder
 */
class RetryConfig
{
    /**
     * 内置指数退避算法的名称，可在配置文件中通过 interval_function 指定.
     */
    public const INTERVAL_FUNCTION_EXPONENTIAL_BACKOFF = 'exponential_backoff';

    /**
     * 等待间隔上限，单位毫秒.
     */
    public const DEFAULT_MAX_INTERVAL = 10000;

    /**
     * 默认的随机抖动比例，10%.
     */
    public const DEFAULT_JITTER = 0.1;

    /**
     * @var callable|null
     */
    private $intervalFunction;

    /**
     * @var callable|null
     */
    private $retryOnResult;

    /**
     * @var callable|null
     */
    private $retryOnException;

    /**
     * @param string[] $retryExceptions  需要重试的异常类型列表
     * @param string[] $ignoreExceptions 不需要重试的异常类型列表
     */
    public function __construct(
        private readonly int $maxAttempts = 3,
        private readonly int $waitDuration = 500,
        ?callable $intervalFunction = null,
        ?callable $retryOnResult = null,
        ?callable $retryOnException = null,
        private readonly array $retryExceptions = [],
        private readonly array $ignoreExceptions = [],
        private readonly bool $failAfterMaxAttempts = false,
        private readonly float $jitter = self::DEFAULT_JITTER,
        private readonly int $maxInterval = self::DEFAULT_MAX_INTERVAL,
    ) {
        $this->intervalFunction = $intervalFunction;
        $this->retryOnResult = $retryOnResult;
        $this->retryOnException = $retryOnException;
    }

    /**
     * 判断异常是否需要重试.
     *
     * 优先级：ignoreExceptions 列表 > retryOnException 回调 >
     * retryExceptions 列表（非空时作为白名单）> 默认。
     *
     * 默认只重试 \Exception；\Error（TypeError 等编程错误）默认不重试，
     * 显式加入 retryExceptions 列表（或通过 retryOnException 回调放行）才重试。
     */
    public function shouldRetryOnException(\Throwable $exception): bool
    {
        foreach ($this->ignoreExceptions as $type) {
            if ($exception instanceof $type) {
                return false;
            }
        }
        if (null !== $this->retryOnException) {
            return (bool) call_user_func($this->retryOnException, $exception);
        }
        if (empty($this->retryExceptions)) {
            // 框架自身抛出的组件异常（熔断拒绝、重试耗尽等）默认不重试：
            // 内层熔断器已拒绝时，重试只会立刻再失败
            if ($exception instanceof ResilienceException) {
                return false;
            }

            return $exception instanceof \Exception;
        }
        foreach ($this->retryExceptions as $type) {
            if ($exception instanceof $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * 计算下一次重试之前的等待间隔，单位毫秒.
     *
     * @param int             $retryAttempts 已经尝试的次数
     * @param \Throwable|null $lastException 上一次调用抛出的异常
     * @param mixed           $result        上一次调用的返回值
     */
    public function getRetryInterval(int $retryAttempts, ?\Throwable $lastException, mixed $result): int
    {
        if (null !== $this->intervalFunction) {
            $interval = (int) call_user_func($this->intervalFunction, $retryAttempts, $this->waitDuration, $lastException, $result);
        } else {
            $interval = $this->waitDuration;
        }
        $interval = max(0, min($interval, $this->maxInterval));

        return $this->applyJitter($interval);
    }

    /**
     * 最大尝试次数（包含第一次调用）.
     */
    public function getMaxAttempts(): int
    {
        return $this->maxAttempts;
    }

    /**
     * 固定等待时长，单位毫秒.
     */
    public function getWaitDuration(): int
    {
        return $this->waitDuration;
    }

    /**
     * 计算等待间隔的回调.
     *
     * 回调签名为 function (int $numOfAttempts, int $waitDuration, ?\Throwable $lastException, mixed $result): int。
     */
    public function getIntervalFunction(): ?callable
    {
        return $this->intervalFunction;
    }

    /**
     * 判断返回值是否需要重试的回调.
     *
     * 回调签名为 function (Retry $retry, mixed $result): bool，
     * 返回 true 表示该返回值需要重试。
     */
    public function getRetryOnResult(): ?callable
    {
        return $this->retryOnResult;
    }

    /**
     * 判断异常是否需要重试的回调.
     */
    public function getRetryOnException(): ?callable
    {
        return $this->retryOnException;
    }

    /**
     * 需要重试的异常类型列表.
     *
     * @return string[]
     */
    public function getRetryExceptions(): array
    {
        return $this->retryExceptions;
    }

    /**
     * 不需要重试的异常类型列表.
     *
     * @return string[]
     */
    public function getIgnoreExceptions(): array
    {
        return $this->ignoreExceptions;
    }

    /**
     * 达到最大次数后是否抛出 MaxRetriesExceededException.
     *
     * 为 false 时，异常场景抛出最后一次异常，返回值场景返回最后一次的结果。
     */
    public function isFailAfterMaxAttempts(): bool
    {
        return $this->failAfterMaxAttempts;
    }

    /**
     * 随机抖动比例，取值范围 [0, 1]，0 表示不抖动.
     */
    public function getJitter(): float
    {
        return $this->jitter;
    }

    /**
     * 等待间隔上限，单位毫秒.
     */
    public function getMaxInterval(): int
    {
        return $this->maxInterval;
    }

    /**
     * 创建一个配置构建器.
     */
    public static function builder(?RetryConfig $config = null): RetryConfigBuilder
    {
        return new RetryConfigBuilder($config);
    }

    /**
     * 默认配置：3 次尝试、500 毫秒基础间隔、指数退避、10% 随机抖动.
     */
    public static function ofDefaults(): RetryConfig
    {
        static $default;
        if (null === $default) {
            $default = new RetryConfig(
                intervalFunction: self::createIntervalFunction(self::INTERVAL_FUNCTION_EXPONENTIAL_BACKOFF),
                jitter: self::DEFAULT_JITTER,
            );
        }

        return $default;
    }

    /**
     * 根据名称创建内置的间隔计算回调.
     *
     * 目前只支持 {@see self::INTERVAL_FUNCTION_EXPONENTIAL_BACKOFF}。
     *
     * @throws \InvalidArgumentException 名称无法识别时抛出
     */
    public static function createIntervalFunction(?string $name): ?callable
    {
        if (null === $name || '' === $name) {
            return null;
        }
        if (self::INTERVAL_FUNCTION_EXPONENTIAL_BACKOFF === strtolower($name)) {
            // maxInterval 不在内层截断（传 PHP_INT_MAX），统一交给
            // getRetryInterval() 末尾的 min($interval, $this->maxInterval)：
            // 否则配置里的 max_interval 超过默认 10 秒时会被内层默认值截掉
            return static function (
                int $numOfAttempts,
                int $waitDuration,
                ?\Throwable $lastException = null,
                mixed $result = null,
            ): int {
                return self::exponentialBackoff($numOfAttempts, $waitDuration, PHP_INT_MAX);
            };
        }

        throw new \InvalidArgumentException(sprintf('Unknown interval function "%s"', $name));
    }

    /**
     * 指数退避算法：min(maxInterval, waitDuration * 2 ^ numOfAttempts).
     */
    public static function exponentialBackoff(
        int $numOfAttempts,
        int $waitDuration,
        int $maxInterval = self::DEFAULT_MAX_INTERVAL,
    ): int {
        if ($numOfAttempts <= 0) {
            return max(0, min($waitDuration, $maxInterval));
        }
        if ($numOfAttempts >= 31) {
            // 2^31 毫秒已经远超任何合理的等待上限
            return $maxInterval;
        }
        $countdown = $waitDuration * (2 ** $numOfAttempts);
        if ($countdown >= $maxInterval) {
            return $maxInterval;
        }

        return max(0, $countdown);
    }

    /**
     * 在基础间隔上叠加随机抖动.
     */
    private function applyJitter(int $interval): int
    {
        $jitter = $this->jitter;
        if ($jitter <= 0.0 || $interval <= 0) {
            return $interval;
        }
        // 在 [1 - jitter, 1 + jitter] 区间内取随机因子
        $factor = 1.0 + ((random_int(0, 1000000) / 1000000) * 2 - 1) * $jitter;

        return max(0, min($this->maxInterval, (int) round($interval * $factor)));
    }
}
