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

use kuiper\event\EventDispatcherAwareInterface;
use kuiper\event\EventDispatcherAwareTrait;
use kuiper\resilience\core\Clock;
use kuiper\resilience\core\Counter;
use kuiper\resilience\core\CounterFactory;
use kuiper\resilience\retry\event\RetryOnError;
use kuiper\resilience\retry\event\RetryOnIgnoredError;
use kuiper\resilience\retry\event\RetryOnRetry;
use kuiper\resilience\retry\event\RetryOnSuccess;
use kuiper\resilience\retry\exception\MaxRetriesExceededException;

/**
 * 重试器的默认实现.
 *
 * 重试之间的等待由注入的 {@see Clock} 负责，因此在 Swoole 协程环境下可以注入协程版的 Clock，
 * 从而避免阻塞整个 worker。
 *
 * 重试计数持有在每次 {@see decorate()} 调用的 {@see RetryState} 上，
 * 同一 Retry 实例可以被并发调用（协程）复用而不互相干扰。
 */
class RetryImpl implements Retry, EventDispatcherAwareInterface
{
    use EventDispatcherAwareTrait;

    private readonly Counter $succeededAfterRetryCounter;

    private readonly Counter $succeededWithoutRetryCounter;

    private readonly Counter $failedAfterRetryCounter;

    private readonly Counter $failedWithoutRetryCounter;

    private readonly RetryMetricsImpl $metrics;

    public function __construct(
        private readonly string $name,
        private readonly RetryConfig $config,
        private readonly Clock $clock,
        CounterFactory $counterFactory,
    ) {
        $this->succeededAfterRetryCounter = $counterFactory->create($this->name.'.succeeded_retry');
        $this->succeededWithoutRetryCounter = $counterFactory->create($this->name.'.succeeded');
        $this->failedAfterRetryCounter = $counterFactory->create($this->name.'.failed_retry');
        $this->failedWithoutRetryCounter = $counterFactory->create($this->name.'.failed');
        $this->metrics = new RetryMetricsImpl(
            $this->succeededAfterRetryCounter,
            $this->succeededWithoutRetryCounter,
            $this->failedAfterRetryCounter,
            $this->failedWithoutRetryCounter
        );
    }

    /**
     * 重试器的名称.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * 重试配置.
     */
    public function getConfig(): RetryConfig
    {
        return $this->config;
    }

    /**
     * {@inheritDoc}
     */
    public function decorate(callable $call): callable
    {
        return function (...$args) use ($call): mixed {
            $state = new RetryState();
            while (true) {
                try {
                    $result = $call(...$args);
                } catch (\Throwable $e) {
                    // onError 内部要么抛出异常，要么等待后继续重试
                    $this->onError($state, $e);
                    continue;
                }
                if ($this->onResult($state, $result)) {
                    continue;
                }
                $this->onComplete($state);

                return $result;
            }
        };
    }

    /**
     * {@inheritDoc}
     */
    public function call(callable $call, ...$args): mixed
    {
        return $this->decorate($call)(...$args);
    }

    /**
     * {@inheritDoc}
     */
    public function getMetrics(): RetryMetrics
    {
        // 稳定实例：RetryMetricsImpl 实时读取计数器，与
        // CircuitBreakerImpl::getMetrics() 保持同一 API 语义
        return $this->metrics;
    }

    /**
     * 调用正常结束时的统计与事件分发.
     */
    protected function onComplete(RetryState $state): void
    {
        $currentNumOfAttempts = $state->numOfAttempts;
        if ($currentNumOfAttempts > 0 && $currentNumOfAttempts < $this->config->getMaxAttempts()) {
            // 重试之后成功
            $this->succeededAfterRetryCounter->increment();
            $this->dispatch(new RetryOnSuccess($this, $currentNumOfAttempts, $state->lastException));

            return;
        }
        if ($currentNumOfAttempts >= $this->config->getMaxAttempts()) {
            // 达到最大次数，结果依然不满足重试条件
            $this->failAfterMaxAttempts($currentNumOfAttempts, $state->lastException);

            return;
        }
        // 首次调用就成功
        $this->succeededWithoutRetryCounter->increment();
    }

    /**
     * 判断返回值是否需要重试，需要重试时完成计数、等待与事件分发.
     */
    protected function onResult(RetryState $state, mixed $result): bool
    {
        $retryOnResult = $this->config->getRetryOnResult();
        if (null === $retryOnResult) {
            return false;
        }
        if (!(bool) call_user_func($retryOnResult, $this, $result)) {
            return false;
        }
        $currentNumberOfAttempts = ++$state->numOfAttempts;
        if ($currentNumberOfAttempts >= $this->config->getMaxAttempts()) {
            return false;
        }
        $this->waitIntervalAfterFailure($currentNumberOfAttempts, null, $result);

        return true;
    }

    /**
     * 处理调用抛出的异常.
     *
     * @throws \Throwable 不需要重试或者重试次数耗尽时抛出
     */
    protected function onError(RetryState $state, \Throwable $exception): void
    {
        if (!$this->config->shouldRetryOnException($exception)) {
            // 不属于重试类型，直接抛出
            $this->failedWithoutRetryCounter->increment();
            $this->dispatch(new RetryOnIgnoredError($this, $exception));
            throw $exception;
        }
        $state->lastException = $exception;
        $currentNumOfAttempts = ++$state->numOfAttempts;
        if ($currentNumOfAttempts >= $this->config->getMaxAttempts()) {
            $this->failAfterMaxAttempts($currentNumOfAttempts, $exception);
            throw $exception;
        }
        $this->waitIntervalAfterFailure($currentNumOfAttempts, $exception, null);
    }

    /**
     * 重试耗尽后的统一处理：计数、分发 RetryOnError，
     * failAfterMaxAttempts 开启时抛 MaxRetriesExceededException.
     *
     * @throws MaxRetriesExceededException 配置开启 failAfterMaxAttempts 时抛出
     */
    private function failAfterMaxAttempts(int $attempts, ?\Throwable $exception): void
    {
        $this->failedAfterRetryCounter->increment();
        $this->dispatch(new RetryOnError($this, $attempts, $exception));
        if ($this->config->isFailAfterMaxAttempts()) {
            throw new MaxRetriesExceededException(sprintf('Max attempts %d reached for retry "%s"', $this->config->getMaxAttempts(), $this->name), 0, $exception);
        }
    }

    /**
     * 等待下一次重试.
     */
    private function waitIntervalAfterFailure(int $numOfAttempts, ?\Throwable $exception, mixed $result): void
    {
        $interval = $this->config->getRetryInterval($numOfAttempts, $exception, $result);
        $this->dispatch(new RetryOnRetry($this, $numOfAttempts, $interval, $exception, $result));
        $this->clock->sleep($interval);
    }

    /**
     * 分发事件，未设置事件分发器时忽略.
     */
    private function dispatch(object $event): void
    {
        $this->eventDispatcher?->dispatch($event);
    }
}
