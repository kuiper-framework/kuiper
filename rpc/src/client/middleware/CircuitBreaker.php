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

namespace kuiper\rpc\client\middleware;

use kuiper\rpc\exception\ConnectionException;
use kuiper\rpc\exception\RequestException;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;

/**
 * @todo implement with kuiper/resilience CircuitBreakerFactory
 *
 * @see https://github.com/kuiper-framework/resilience
 */
class CircuitBreaker implements MiddlewareInterface
{
    public const STATE_CLOSED = 0;
    public const STATE_OPEN = 1;
    public const STATE_HALF_OPEN = 2;

    private int $state = self::STATE_CLOSED;
    private int $failureCount = 0;
    private int $successCount = 0;
    private float $lastFailureTime = 0;
    /** @var \Swoole\Coroutine\Channel|null channel used as mutex for Swoole coroutine safety, null in non-Swoole env */
    private ?\Swoole\Coroutine\Channel $channel = null;
    private int $halfOpenMaxAttempts = 1;

    public function __construct(
        private readonly string $serviceName,
        private readonly int $failureThreshold = 5,
        private readonly int $recoveryTimeout = 30,
        private readonly ?CircuitBreakerMetricsInterface $metrics = null,
    ) {
        if (extension_loaded('swoole')
            && class_exists(\Swoole\Coroutine\Channel::class)
            && \Swoole\Coroutine::getCid() >= 0) {
            $this->channel = new \Swoole\Coroutine\Channel(1);
            $this->channel->push(true);
        }
    }

    public function process(RpcRequestInterface $request, RpcRequestHandlerInterface $handler): RpcResponseInterface
    {
        // 只在读写熔断器状态的临界区加锁；远程调用本身在锁外执行，
        // 全程持锁会把同一服务的所有并发请求完全串行化，熔断器变成吞吐瓶颈
        $probeReserved = false;
        $this->lock();
        try {
            $this->checkPermission();
            if (self::STATE_HALF_OPEN === $this->state) {
                // 预占 half-open 探测名额，防止并发探测同时穿透
                ++$this->successCount;
                $probeReserved = true;
            }
        } finally {
            $this->unlock();
        }

        try {
            $response = $handler->handle($request);
            $this->lock();
            try {
                $this->onSuccess();
            } finally {
                $this->unlock();
            }

            return $response;
        } catch (ConnectionException|RequestException $e) {
            // 只对传输层异常计熔断：业务异常（如服务端返回的 RpcResponseException）
            // 计入失败会让一次业务 404/参数错误累计打开整个服务的熔断，其余异常直接冒泡
            $this->lock();
            try {
                $this->onFailure();
            } finally {
                $this->unlock();
            }

            throw $e;
        } catch (\Throwable $e) {
            // 其余异常（序列化、地址解析等非传输层错误）不计熔断失败，
            // 但必须归还 half-open 预占的探测名额：否则预占计数永远停在上限，
            // 熔断器会永久卡在 half-open 拒绝所有请求
            if ($probeReserved) {
                $this->lock();
                try {
                    $this->releaseProbeSlot();
                } finally {
                    $this->unlock();
                }
            }

            throw $e;
        }
    }

    /**
     * 归还 half-open 预占的探测名额.
     */
    private function releaseProbeSlot(): void
    {
        if (self::STATE_HALF_OPEN === $this->state && $this->successCount > 0) {
            --$this->successCount;
        }
    }

    /**
     * 检查当前是否放行请求（open 且未到恢复时间则拒绝）.
     */
    private function checkPermission(): void
    {
        if (self::STATE_OPEN === $this->state) {
            if (microtime(true) - $this->lastFailureTime > $this->recoveryTimeout) {
                $this->transitionTo(self::STATE_HALF_OPEN);
                $this->successCount = 0;
            } else {
                $this->metrics?->onCallNotPermitted($this->serviceName);
                throw new \RuntimeException("Circuit breaker open for {$this->serviceName}");
            }
        }

        // 在 half_open 状态下，只允许一个请求穿透
        if (self::STATE_HALF_OPEN === $this->state && $this->successCount >= $this->halfOpenMaxAttempts) {
            throw new \RuntimeException("Circuit breaker half-open for {$this->serviceName}, waiting for previous probe");
        }
    }

    private function onSuccess(): void
    {
        ++$this->successCount;
        if (self::STATE_HALF_OPEN === $this->state) {
            // half_open 状态下成功，重置回 closed
            $this->transitionTo(self::STATE_CLOSED);
            $this->failureCount = 0;
        }
        $this->metrics?->onSuccess($this->serviceName);
    }

    private function onFailure(): void
    {
        ++$this->failureCount;
        $this->lastFailureTime = microtime(true);
        if (self::STATE_HALF_OPEN === $this->state) {
            // half_open 探测失败，立即回到 open
            $this->transitionTo(self::STATE_OPEN);
        } elseif ($this->failureCount >= $this->failureThreshold) {
            $this->transitionTo(self::STATE_OPEN);
        }
        $this->metrics?->onFailure($this->serviceName);
    }

    private function transitionTo(int $newState): void
    {
        if ($this->state !== $newState) {
            $from = $this->state;
            $this->state = $newState;
            $this->metrics?->onStateTransition($this->serviceName, $from, $newState);
        }
    }

    private function lock(): void
    {
        if (null !== $this->channel) {
            $this->channel->pop();
        }
    }

    private function unlock(): void
    {
        if (null !== $this->channel) {
            $this->channel->push(true);
        }
    }

    public function getState(): int
    {
        return $this->state;
    }
}
