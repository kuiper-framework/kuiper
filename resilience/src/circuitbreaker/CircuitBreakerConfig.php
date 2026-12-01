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
 * 熔断器配置.
 */
class CircuitBreakerConfig
{
    /**
     * OPEN 状态下等待多久之后进入 HALF_OPEN 的回调.
     */
    private readonly \Closure $waitIntervalFunctionInOpenState;

    /**
     * 判断返回结果是否视为失败的回调.
     */
    private readonly ?\Closure $resultPredicate;

    /**
     * 判断异常是否被忽略的回调.
     */
    private readonly ?\Closure $ignoreExceptionPredicate;

    /**
     * 判断异常是否记为失败的回调.
     */
    private readonly ?\Closure $recordExceptionPredicate;

    /**
     * @param string[] $ignoreExceptions 被忽略的异常类名列表
     * @param string[] $recordExceptions 记为失败的异常类名列表
     */
    public function __construct(
        private readonly float $failureRateThreshold,
        private readonly float $slowCallRateThreshold,
        private readonly int $slowCallDurationThreshold,
        private readonly int $permittedNumberOfCallsInHalfOpenState,
        private readonly int $maxWaitDurationInHalfOpenState,
        private readonly SlideWindowType $slidingWindowType,
        private readonly int $slidingWindowSize,
        private readonly int $minimumNumberOfCalls,
        callable $waitIntervalFunctionInOpenState,
        ?callable $resultPredicate,
        private readonly array $ignoreExceptions,
        ?callable $ignoreExceptionPredicate,
        private readonly array $recordExceptions,
        ?callable $recordExceptionPredicate,
    ) {
        $this->waitIntervalFunctionInOpenState = \Closure::fromCallable($waitIntervalFunctionInOpenState);
        $this->resultPredicate = null === $resultPredicate ? null : \Closure::fromCallable($resultPredicate);
        $this->ignoreExceptionPredicate = null === $ignoreExceptionPredicate ? null : \Closure::fromCallable($ignoreExceptionPredicate);
        $this->recordExceptionPredicate = null === $recordExceptionPredicate ? null : \Closure::fromCallable($recordExceptionPredicate);
    }

    /**
     * 返回 true 表示该结果应当计为失败.
     *
     * @param mixed $result 被保护调用的返回值
     */
    public function isFailureResult(mixed $result): bool
    {
        if (null === $this->resultPredicate) {
            return false;
        }

        return (bool) ($this->resultPredicate)($result);
    }

    /**
     * 该异常是否被忽略，既不计入成功也不计入失败.
     */
    public function shouldIgnoreException(\Exception $exception): bool
    {
        foreach ($this->ignoreExceptions as $type) {
            if (is_a($exception, $type)) {
                return true;
            }
        }
        if (null !== $this->ignoreExceptionPredicate) {
            return (bool) ($this->ignoreExceptionPredicate)($exception);
        }

        return false;
    }

    /**
     * 该异常是否计为失败.
     */
    public function isFailureException(\Exception $exception): bool
    {
        foreach ($this->recordExceptions as $type) {
            if (is_a($exception, $type)) {
                return true;
            }
        }
        if (null !== $this->recordExceptionPredicate) {
            return (bool) ($this->recordExceptionPredicate)($exception);
        }

        return true;
    }

    /**
     * OPEN 状态下第 $attempts 次尝试需要等待的时长（毫秒）.
     */
    public function getWaitIntervalInOpenState(int $attempts): int
    {
        return (int) ($this->waitIntervalFunctionInOpenState)($attempts);
    }

    public function getFailureRateThreshold(): float
    {
        return $this->failureRateThreshold;
    }

    public function getSlowCallRateThreshold(): float
    {
        return $this->slowCallRateThreshold;
    }

    public function getSlowCallDurationThreshold(): int
    {
        return $this->slowCallDurationThreshold;
    }

    public function getPermittedNumberOfCallsInHalfOpenState(): int
    {
        return $this->permittedNumberOfCallsInHalfOpenState;
    }

    /**
     * @deprecated 该配置从未被状态机消费（{@see HalfOpenState} 不读取它），
     *             设置后没有任何效果，将在下个大版本移除。半开状态的超时
     *             判定由探测结果驱动，不需要独立的最大停留时长。
     */
    public function getMaxWaitDurationInHalfOpenState(): int
    {
        return $this->maxWaitDurationInHalfOpenState;
    }

    public function getSlidingWindowType(): SlideWindowType
    {
        return $this->slidingWindowType;
    }

    public function getSlidingWindowSize(): int
    {
        return $this->slidingWindowSize;
    }

    public function getMinimumNumberOfCalls(): int
    {
        return $this->minimumNumberOfCalls;
    }

    public function getWaitIntervalFunctionInOpenState(): \Closure
    {
        return $this->waitIntervalFunctionInOpenState;
    }

    public function getResultPredicate(): ?\Closure
    {
        return $this->resultPredicate;
    }

    /**
     * @return string[]
     */
    public function getIgnoreExceptions(): array
    {
        return $this->ignoreExceptions;
    }

    public function getIgnoreExceptionPredicate(): ?\Closure
    {
        return $this->ignoreExceptionPredicate;
    }

    /**
     * @return string[]
     */
    public function getRecordExceptions(): array
    {
        return $this->recordExceptions;
    }

    public function getRecordExceptionPredicate(): ?\Closure
    {
        return $this->recordExceptionPredicate;
    }

    /**
     * 创建一个配置构建器.
     */
    public static function builder(?CircuitBreakerConfig $config = null): CircuitBreakerConfigBuilder
    {
        return new CircuitBreakerConfigBuilder($config);
    }

    /**
     * 默认配置.
     */
    public static function ofDefaults(): CircuitBreakerConfig
    {
        static $default;
        if (null === $default) {
            $default = self::builder()->build();
        }

        return $default;
    }
}
