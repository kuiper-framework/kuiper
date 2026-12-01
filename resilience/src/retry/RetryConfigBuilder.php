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
 * 重试配置构建器.
 *
 * 默认值与 {@see RetryConfig::ofDefaults()} 保持一致：3 次尝试、500 毫秒基础间隔、
 * 指数退避、10% 随机抖动。
 */
class RetryConfigBuilder
{
    /**
     * 最大尝试次数（包含第一次调用）.
     */
    private int $maxAttempts;

    /**
     * 两次重试之间的基础等待时长，单位毫秒.
     */
    private int $waitDuration;

    /**
     * 计算等待间隔的回调.
     *
     * @var callable|null
     */
    private $intervalFunction;

    /**
     * 判断返回值是否需要重试的回调，返回 true 表示需要重试.
     *
     * @var callable|null
     */
    private $retryOnResult;

    /**
     * 判断异常是否需要重试的回调，返回 true 表示需要重试.
     *
     * @var callable|null
     */
    private $retryOnException;

    /**
     * 需要重试的异常类型列表，支持子类.
     *
     * @var string[]
     */
    private array $retryExceptions = [];

    /**
     * 不需要重试的异常类型列表，支持子类.
     *
     * @var string[]
     */
    private array $ignoreExceptions = [];

    /**
     * 达到最大次数后是否抛出 MaxRetriesExceededException.
     */
    private bool $failAfterMaxAttempts = false;

    /**
     * 随机抖动比例，取值范围 [0, 1].
     */
    private float $jitter;

    /**
     * 等待间隔上限，单位毫秒.
     */
    private int $maxInterval;

    public function __construct(?RetryConfig $config = null)
    {
        if (null !== $config) {
            $this->maxAttempts = $config->getMaxAttempts();
            $this->waitDuration = $config->getWaitDuration();
            $this->intervalFunction = $config->getIntervalFunction();
            $this->retryOnResult = $config->getRetryOnResult();
            $this->retryOnException = $config->getRetryOnException();
            $this->retryExceptions = $config->getRetryExceptions();
            $this->ignoreExceptions = $config->getIgnoreExceptions();
            $this->failAfterMaxAttempts = $config->isFailAfterMaxAttempts();
            $this->jitter = $config->getJitter();
            $this->maxInterval = $config->getMaxInterval();
        } else {
            $this->maxAttempts = 3;
            $this->waitDuration = 500;
            $this->intervalFunction = RetryConfig::createIntervalFunction(RetryConfig::INTERVAL_FUNCTION_EXPONENTIAL_BACKOFF);
            $this->jitter = RetryConfig::DEFAULT_JITTER;
            $this->maxInterval = RetryConfig::DEFAULT_MAX_INTERVAL;
        }
    }

    public function getMaxAttempts(): int
    {
        return $this->maxAttempts;
    }

    public function setMaxAttempts(int $maxAttempts): RetryConfigBuilder
    {
        $this->maxAttempts = $maxAttempts;

        return $this;
    }

    public function getWaitDuration(): int
    {
        return $this->waitDuration;
    }

    public function setWaitDuration(int $waitDuration): RetryConfigBuilder
    {
        $this->waitDuration = $waitDuration;

        return $this;
    }

    public function getIntervalFunction(): ?callable
    {
        return $this->intervalFunction;
    }

    /**
     * 设置计算等待间隔的回调.
     *
     * 回调签名为 function (int $numOfAttempts, int $waitDuration, ?\Throwable $lastException, mixed $result): int。
     */
    public function setIntervalFunction(?callable $intervalFunction): RetryConfigBuilder
    {
        $this->intervalFunction = $intervalFunction;

        return $this;
    }

    public function getRetryOnResult(): ?callable
    {
        return $this->retryOnResult;
    }

    /**
     * 设置判断返回值是否需要重试的回调.
     */
    public function setRetryOnResult(?callable $retryOnResult): RetryConfigBuilder
    {
        $this->retryOnResult = $retryOnResult;

        return $this;
    }

    public function getRetryOnException(): ?callable
    {
        return $this->retryOnException;
    }

    /**
     * 设置判断异常是否需要重试的回调.
     */
    public function setRetryOnException(?callable $retryOnException): RetryConfigBuilder
    {
        $this->retryOnException = $retryOnException;

        return $this;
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
     * 设置需要重试的异常类型列表.
     *
     * @param string[] $retryExceptions
     */
    public function setRetryExceptions(array $retryExceptions): RetryConfigBuilder
    {
        $this->retryExceptions = $retryExceptions;

        return $this;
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
     * 设置不需要重试的异常类型列表.
     *
     * @param string[] $ignoreExceptions
     */
    public function setIgnoreExceptions(array $ignoreExceptions): RetryConfigBuilder
    {
        $this->ignoreExceptions = $ignoreExceptions;

        return $this;
    }

    public function isFailAfterMaxAttempts(): bool
    {
        return $this->failAfterMaxAttempts;
    }

    /**
     * 设置达到最大次数后是否抛出 MaxRetriesExceededException.
     */
    public function setFailAfterMaxAttempts(bool $failAfterMaxAttempts): RetryConfigBuilder
    {
        $this->failAfterMaxAttempts = $failAfterMaxAttempts;

        return $this;
    }

    public function getJitter(): float
    {
        return $this->jitter;
    }

    /**
     * 设置随机抖动比例，取值范围 [0, 1]，0 表示不抖动.
     */
    public function setJitter(float $jitter): RetryConfigBuilder
    {
        $this->jitter = max(0.0, min(1.0, $jitter));

        return $this;
    }

    public function getMaxInterval(): int
    {
        return $this->maxInterval;
    }

    /**
     * 设置等待间隔上限，单位毫秒.
     */
    public function setMaxInterval(int $maxInterval): RetryConfigBuilder
    {
        $this->maxInterval = max(0, $maxInterval);

        return $this;
    }

    /**
     * @throws \InvalidArgumentException maxAttempts 小于 1 时抛出
     */
    public function build(): RetryConfig
    {
        if ($this->maxAttempts < 1) {
            throw new \InvalidArgumentException(sprintf('max_attempts must be >= 1, got %d', $this->maxAttempts));
        }

        return new RetryConfig(
            $this->maxAttempts,
            $this->waitDuration,
            $this->intervalFunction,
            $this->retryOnResult,
            $this->retryOnException,
            $this->retryExceptions,
            $this->ignoreExceptions,
            $this->failAfterMaxAttempts,
            $this->jitter,
            $this->maxInterval
        );
    }
}
