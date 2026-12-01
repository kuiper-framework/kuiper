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
 * 熔断器配置构建器.
 */
class CircuitBreakerConfigBuilder
{
    private const DEFAULT_WAIT_INTERVAL_IN_OPEN_STATE = 60000;

    /**
     * 失败率阈值（百分比）.
     * 失败率大于等于该阈值时熔断器转入 OPEN 状态并开始短路请求.
     */
    private float $failureRateThreshold = 50.0;

    /**
     * 慢调用率阈值（百分比）.
     * 慢调用率大于等于该阈值时熔断器转入 OPEN 状态并开始短路请求.
     */
    private float $slowCallRateThreshold = 100.0;

    /**
     * 慢调用耗时阈值（毫秒）.
     * 超过该耗时的调用被视为慢调用.
     */
    private int $slowCallDurationThreshold = 10000;

    /**
     * HALF_OPEN 状态下允许通过的请求数量.
     */
    private int $permittedNumberOfCallsInHalfOpenState = 10;

    /**
     * HALF_OPEN 状态下最长停留时间（毫秒）.
     * 0 表示无限等待，直到所有允许的调用完成.
     */
    private int $maxWaitDurationInHalfOpenState = 0;

    /**
     * CLOSED 状态下记录调用结果的滑动窗口类型.
     */
    private SlideWindowType $slidingWindowType = SlideWindowType::COUNT_BASED;

    /**
     * CLOSED 状态下记录调用结果的滑动窗口大小.
     */
    private int $slidingWindowSize = 100;

    /**
     * 计算失败率与慢调用率之前所需的最小调用次数.
     */
    private int $minimumNumberOfCalls = 100;

    /**
     * OPEN 状态持续多久之后进入 HALF_OPEN 的回调.
     */
    private \Closure $waitIntervalFunctionInOpenState;

    /**
     * 判断返回结果是否视为失败的回调.
     */
    private ?\Closure $resultPredicate = null;

    /**
     * 被忽略的异常类名列表，这些异常既不计入成功也不计入失败.
     *
     * @var string[]
     */
    private array $ignoreExceptions = [];

    /**
     * 判断异常是否被忽略的回调.
     */
    private ?\Closure $ignoreExceptionPredicate = null;

    /**
     * 记为失败的异常类名列表.
     *
     * @var string[]
     */
    private array $recordExceptions = [];

    /**
     * 判断异常是否记为失败的回调.
     */
    private ?\Closure $recordExceptionPredicate = null;

    /**
     * CircuitBreakerConfigBuilder constructor.
     */
    public function __construct(?CircuitBreakerConfig $config = null)
    {
        if (null !== $config) {
            $this->failureRateThreshold = $config->getFailureRateThreshold();
            $this->slowCallRateThreshold = $config->getSlowCallRateThreshold();
            $this->slowCallDurationThreshold = $config->getSlowCallDurationThreshold();
            $this->permittedNumberOfCallsInHalfOpenState = $config->getPermittedNumberOfCallsInHalfOpenState();
            $this->maxWaitDurationInHalfOpenState = $config->getMaxWaitDurationInHalfOpenState();
            $this->slidingWindowType = $config->getSlidingWindowType();
            $this->slidingWindowSize = $config->getSlidingWindowSize();
            $this->minimumNumberOfCalls = $config->getMinimumNumberOfCalls();
            $this->waitIntervalFunctionInOpenState = $config->getWaitIntervalFunctionInOpenState();
            $this->resultPredicate = $config->getResultPredicate();
            $this->ignoreExceptions = $config->getIgnoreExceptions();
            $this->ignoreExceptionPredicate = $config->getIgnoreExceptionPredicate();
            $this->recordExceptions = $config->getRecordExceptions();
            $this->recordExceptionPredicate = $config->getRecordExceptionPredicate();
        } else {
            $this->setWaitIntervalInOpenState(self::DEFAULT_WAIT_INTERVAL_IN_OPEN_STATE);
        }
    }

    public function getFailureRateThreshold(): float
    {
        return $this->failureRateThreshold;
    }

    public function setFailureRateThreshold(float $failureRateThreshold): self
    {
        $this->failureRateThreshold = $failureRateThreshold;

        return $this;
    }

    public function getSlowCallRateThreshold(): float
    {
        return $this->slowCallRateThreshold;
    }

    public function setSlowCallRateThreshold(float $slowCallRateThreshold): self
    {
        $this->slowCallRateThreshold = $slowCallRateThreshold;

        return $this;
    }

    public function getSlowCallDurationThreshold(): int
    {
        return $this->slowCallDurationThreshold;
    }

    public function setSlowCallDurationThreshold(int $slowCallDurationThreshold): self
    {
        $this->slowCallDurationThreshold = $slowCallDurationThreshold;

        return $this;
    }

    public function getPermittedNumberOfCallsInHalfOpenState(): int
    {
        return $this->permittedNumberOfCallsInHalfOpenState;
    }

    public function setPermittedNumberOfCallsInHalfOpenState(int $permittedNumberOfCallsInHalfOpenState): self
    {
        $this->permittedNumberOfCallsInHalfOpenState = $permittedNumberOfCallsInHalfOpenState;

        return $this;
    }

    /**
     * @deprecated 该配置从未被状态机消费（{@see HalfOpenState} 不读取它），
     *             设置后没有任何效果，将在下个大版本移除
     */
    public function getMaxWaitDurationInHalfOpenState(): int
    {
        return $this->maxWaitDurationInHalfOpenState;
    }

    /**
     * @deprecated 该配置从未被状态机消费（{@see HalfOpenState} 不读取它），
     *             设置后没有任何效果，将在下个大版本移除
     */
    public function setMaxWaitDurationInHalfOpenState(int $maxWaitDurationInHalfOpenState): self
    {
        $this->maxWaitDurationInHalfOpenState = $maxWaitDurationInHalfOpenState;

        return $this;
    }

    public function getSlidingWindowType(): SlideWindowType
    {
        return $this->slidingWindowType;
    }

    public function setSlidingWindowType(SlideWindowType $slidingWindowType): self
    {
        $this->slidingWindowType = $slidingWindowType;

        return $this;
    }

    public function getSlidingWindowSize(): int
    {
        return $this->slidingWindowSize;
    }

    public function setSlidingWindowSize(int $slidingWindowSize): self
    {
        $this->slidingWindowSize = $slidingWindowSize;

        return $this;
    }

    public function getMinimumNumberOfCalls(): int
    {
        return $this->minimumNumberOfCalls;
    }

    public function setMinimumNumberOfCalls(int $minimumNumberOfCalls): self
    {
        $this->minimumNumberOfCalls = $minimumNumberOfCalls;

        return $this;
    }

    public function getWaitIntervalFunctionInOpenState(): \Closure
    {
        return $this->waitIntervalFunctionInOpenState;
    }

    /**
     * 设置 OPEN 状态的固定等待时长（毫秒）.
     */
    public function setWaitIntervalInOpenState(int $interval): self
    {
        $this->waitIntervalFunctionInOpenState = static fn (int $attempts = 0): int => $interval;

        return $this;
    }

    /**
     * 设置 OPEN 状态的等待时长回调，参数为已经尝试的次数.
     */
    public function setWaitIntervalFunctionInOpenState(callable $waitIntervalFunctionInOpenState): self
    {
        $this->waitIntervalFunctionInOpenState = \Closure::fromCallable($waitIntervalFunctionInOpenState);

        return $this;
    }

    public function getResultPredicate(): ?\Closure
    {
        return $this->resultPredicate;
    }

    /**
     * 设置判断返回结果是否视为失败的回调.
     */
    public function setResultPredicate(callable $resultPredicate): self
    {
        $this->resultPredicate = \Closure::fromCallable($resultPredicate);

        return $this;
    }

    /**
     * @return string[]
     */
    public function getIgnoreExceptions(): array
    {
        return $this->ignoreExceptions;
    }

    /**
     * @param string[] $ignoreExceptions
     */
    public function setIgnoreExceptions(array $ignoreExceptions): self
    {
        $this->ignoreExceptions = array_values(array_map(strval(...), $ignoreExceptions));

        return $this;
    }

    public function getIgnoreExceptionPredicate(): ?\Closure
    {
        return $this->ignoreExceptionPredicate;
    }

    /**
     * 设置判断异常是否被忽略的回调.
     */
    public function setIgnoreExceptionPredicate(callable $ignoreExceptionPredicate): self
    {
        $this->ignoreExceptionPredicate = \Closure::fromCallable($ignoreExceptionPredicate);

        return $this;
    }

    /**
     * @return string[]
     */
    public function getRecordExceptions(): array
    {
        return $this->recordExceptions;
    }

    /**
     * @param string[] $recordExceptions
     */
    public function setRecordExceptions(array $recordExceptions): self
    {
        $this->recordExceptions = array_values(array_map(strval(...), $recordExceptions));

        return $this;
    }

    public function getRecordExceptionPredicate(): ?\Closure
    {
        return $this->recordExceptionPredicate;
    }

    /**
     * 设置判断异常是否记为失败的回调.
     */
    public function setRecordExceptionPredicate(callable $recordExceptionPredicate): self
    {
        $this->recordExceptionPredicate = \Closure::fromCallable($recordExceptionPredicate);

        return $this;
    }

    /**
     * 构建熔断器配置.
     *
     * @throws \InvalidArgumentException 窗口大小 / 最少调用数 / 半开放行数
     *                                   小于 1 时抛出（否则滑动窗口取模会除零）
     */
    public function build(): CircuitBreakerConfig
    {
        if ($this->slidingWindowSize < 1) {
            throw new \InvalidArgumentException(sprintf('sliding_window_size must be >= 1, got %d', $this->slidingWindowSize));
        }
        if ($this->minimumNumberOfCalls < 1) {
            throw new \InvalidArgumentException(sprintf('minimum_number_of_calls must be >= 1, got %d', $this->minimumNumberOfCalls));
        }
        if ($this->permittedNumberOfCallsInHalfOpenState < 1) {
            throw new \InvalidArgumentException(sprintf('permitted_number_of_calls_in_half_open_state must be >= 1, got %d', $this->permittedNumberOfCallsInHalfOpenState));
        }

        return new CircuitBreakerConfig(
            $this->failureRateThreshold,
            $this->slowCallRateThreshold,
            $this->slowCallDurationThreshold,
            $this->permittedNumberOfCallsInHalfOpenState,
            $this->maxWaitDurationInHalfOpenState,
            $this->slidingWindowType,
            $this->slidingWindowSize,
            $this->minimumNumberOfCalls,
            $this->waitIntervalFunctionInOpenState,
            $this->resultPredicate,
            $this->ignoreExceptions,
            $this->ignoreExceptionPredicate,
            $this->recordExceptions,
            $this->recordExceptionPredicate
        );
    }
}
