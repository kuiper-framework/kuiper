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

use kuiper\event\EventDispatcherAwareInterface;
use kuiper\event\EventDispatcherAwareTrait;
use kuiper\event\NullEventDispatcher;
use kuiper\resilience\circuitbreaker\event\CircuitBreakerOnError;
use kuiper\resilience\circuitbreaker\event\CircuitBreakerOnIgnoredError;
use kuiper\resilience\circuitbreaker\event\CircuitBreakerOnStateTransition;
use kuiper\resilience\circuitbreaker\event\CircuitBreakerOnSuccess;
use kuiper\resilience\circuitbreaker\exception\IllegalStateTransitionException;
use kuiper\resilience\circuitbreaker\exception\ResultWasFailureException;
use kuiper\resilience\core\Clock;
use kuiper\resilience\core\Counter;
use kuiper\resilience\core\CounterFactory;
use kuiper\resilience\core\MetricsFactory;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * 熔断器实现.
 */
class CircuitBreakerImpl implements CircuitBreaker, EventDispatcherAwareInterface
{
    use EventDispatcherAwareTrait;

    private const NOT_PERMITTED_CALLS = '.not_permitted_calls';
    private const NOT_PERMITTED_CALLS_HALF_OPEN = '.not_permitted_calls.half_open';
    private const CALLS_HALF_OPEN = '.calls_half_open';

    private readonly CircuitBreakerMetrics $metrics;

    private readonly CircuitBreakerMetrics $halfStateMetrics;

    private readonly Counter $permittedNumberOfCallsInHalfOpenState;

    private CircuitBreakerState $state;

    public function __construct(
        private readonly string $name,
        private readonly CircuitBreakerConfig $config,
        private readonly Clock $clock,
        private readonly StateStore $stateStore,
        private readonly CounterFactory $counterFactory,
        MetricsFactory $metricsFactory,
    ) {
        $metrics = $metricsFactory->create($name, $config->getSlidingWindowType(), $config->getSlidingWindowSize());
        $this->metrics = new CircuitBreakerMetricsImpl(
            $counterFactory->create($name.self::NOT_PERMITTED_CALLS),
            $metrics,
            $config
        );
        $halfStateMetrics = $metricsFactory->create($name.'.half_state', SlideWindowType::COUNT_BASED, $config->getPermittedNumberOfCallsInHalfOpenState());
        // 半开的拒绝数使用独立计数器：若与主指标共用同一键（AbstractCounterFactory
        // 按名称缓存，会拿到同一个 Counter 实例），HALF_OPEN 期间配额耗尽的拒绝
        // 会混入 getMetrics() 的结果，与 getNumberOfNotPermittedCalls() 的契约矛盾
        $this->halfStateMetrics = new CircuitBreakerMetricsImpl(
            $counterFactory->create($name.self::NOT_PERMITTED_CALLS_HALF_OPEN),
            $halfStateMetrics,
            $config
        );
        $this->permittedNumberOfCallsInHalfOpenState = $counterFactory->create($name.self::CALLS_HALF_OPEN);
        // 默认事件分发器在构造期注入，避免 getEventDispatcher() 在读取时
        // 惰性写入（getter 有副作用），与 RetryImpl 的 null-safe 分发保持一致
        $this->eventDispatcher = new NullEventDispatcher();
        $this->state = new ClosedState($this);
        $this->reset();
    }

    /**
     * {@inheritDoc}
     */
    public function decorate(callable $call): callable
    {
        return function (mixed ...$args) use ($call) {
            $this->reset();
            $this->state->acquirePermission();
            $start = $this->getCurrentTimestamp();
            try {
                $result = $call(...$args);
                $duration = $this->getCurrentTimestamp() - $start;
                $this->onResult($duration, $result);

                return $result;
            } catch (\Throwable $exception) {
                // 与 RetryImpl 一致捕获 \Throwable：\Error（TypeError 等）
                // 绕过统计会让熔断器对编程错误视而不见
                $duration = $this->getCurrentTimestamp() - $start;
                $this->onError($duration, $exception);
                throw $exception;
            }
        };
    }

    /**
     * 记录一次异常.
     *
     * @param int        $duration        本次调用耗时（毫秒）
     * @param \Throwable $exception       捕获到的异常（含 \Error）
     * @param bool       $shouldNotIgnore 是否忽略配置中的忽略规则
     */
    public function onError(int $duration, \Throwable $exception, bool $shouldNotIgnore = false): void
    {
        if ($shouldNotIgnore) {
            $this->dispatch(new CircuitBreakerOnError($this, $duration, $exception));
            $this->state->onError($duration, $exception);
        } elseif ($this->config->shouldIgnoreException($exception)) {
            $this->state->releasePermission();
            $this->dispatch(new CircuitBreakerOnIgnoredError($this, $duration, $exception));
        } elseif ($this->config->isFailureException($exception)) {
            $this->dispatch(new CircuitBreakerOnError($this, $duration, $exception));
            $this->state->onError($duration, $exception);
        } else {
            $this->onSuccess($duration);
        }
    }

    /**
     * 记录一次正常返回的调用.
     *
     * @param int   $duration 本次调用耗时（毫秒）
     * @param mixed $result   调用返回值
     */
    public function onResult(int $duration, mixed $result): void
    {
        if ($this->config->isFailureResult($result)) {
            $this->onError($duration, new ResultWasFailureException($this, $result), true);
        } else {
            $this->onSuccess($duration);
        }
    }

    /**
     * 从状态存储中恢复熔断器状态.
     */
    public function reset(): void
    {
        $state = $this->stateStore->getState($this->name);
        switch ($state) {
            case State::OPEN:
                $openAt = $this->stateStore->getOpenAt($this->name);
                if (0 === $openAt) {
                    $this->stateStore->clear($this->name);
                    $this->reset();

                    return;
                }

                $this->state = new OpenState($this, $this->restoreAttempts(), $openAt);
                break;
            case State::HALF_OPEN:
                if (State::HALF_OPEN !== $this->state->getState()) {
                    $this->resetPermittedNumberOfCallsInHalfOpenState();
                }
                $this->state = new HalfOpenState(
                    $this,
                    $this->restoreAttempts(),
                    $this->halfStateMetrics,
                    $this->permittedNumberOfCallsInHalfOpenState
                );
                break;
            case State::FORCED_OPEN:
                $this->state = new ForcedOpenState($this, $this->restoreAttempts());
                break;
            case State::DISABLED:
                $this->state = new DisabledState();
                break;
            default:
                $this->state = new ClosedState($this);
        }
    }

    /**
     * 记录一次成功调用.
     */
    public function onSuccess(int $duration): void
    {
        $this->dispatch(new CircuitBreakerOnSuccess($this, $duration));
        $this->state->onSuccess($duration);
    }

    /**
     * 尝试获取调用许可.
     */
    public function tryAcquirePermission(): bool
    {
        return $this->state->tryAcquirePermission();
    }

    /**
     * 当前时间戳（毫秒）.
     */
    public function getCurrentTimestamp(): int
    {
        return $this->clock->getTimeInMillis();
    }

    /**
     * {@inheritDoc}
     */
    public function call(callable $call, mixed ...$args): mixed
    {
        return $this->decorate($call)(...$args);
    }

    /**
     * {@inheritDoc}
     */
    public function getMetrics(): CircuitBreakerMetrics
    {
        return $this->metrics;
    }

    /**
     * 事件分发器，未设置时使用空实现.
     */
    public function getEventDispatcher(): EventDispatcherInterface
    {
        return $this->eventDispatcher ?? new NullEventDispatcher();
    }

    public function getConfig(): CircuitBreakerConfig
    {
        return $this->config;
    }

    public function getState(): State
    {
        return $this->state->getState();
    }

    public function getClock(): Clock
    {
        return $this->clock;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * 触发事件.
     */
    private function dispatch(object $event): void
    {
        $this->eventDispatcher?->dispatch($event);
    }

    /**
     * 执行状态转换.
     *
     * @param State                                              $newState          目标状态
     * @param \Closure(CircuitBreakerState): CircuitBreakerState $newStateGenerator 目标状态的构造闭包
     */
    private function stateTransition(State $newState, \Closure $newStateGenerator): void
    {
        $currentState = $this->state->getState();
        if (!$currentState->canTransitionTo($newState)) {
            throw new IllegalStateTransitionException("Cannot transit state from {$currentState->name} to {$newState->name}");
        }
        $this->state = $newStateGenerator($this->state);
        $this->stateStore->setState($this->name, $this->state->getState());
        // attempts 必须与状态一起持久化：reset() 会在每次调用前从存储恢复状态，
        // 若只存状态不存 attempts，OPEN 等待时长将永远按第一次的值计算
        $this->stateStore->setAttempts($this->name, $this->state->attempts());
        $this->dispatch(new CircuitBreakerOnStateTransition($this, $currentState, $newState));
    }

    /**
     * 转入 OPEN 状态.
     */
    public function transitionToOpenState(): void
    {
        $this->stateTransition(State::OPEN, function (CircuitBreakerState $currentState): CircuitBreakerState {
            $currentTimestamp = $this->getCurrentTimestamp();

            return new OpenState($this, $currentState->attempts() + 1, $currentTimestamp);
        });
    }

    /**
     * 转入 HALF_OPEN 状态.
     */
    public function transitionToHalfOpen(): void
    {
        $this->stateTransition(State::HALF_OPEN, function (CircuitBreakerState $currentState): CircuitBreakerState {
            $this->halfStateMetrics->reset();
            $this->resetPermittedNumberOfCallsInHalfOpenState();

            return $this->createHalfOpenState($currentState->attempts());
        });
    }

    /**
     * 转入 CLOSED 状态.
     */
    public function transitionToCloseState(): void
    {
        $this->stateTransition(State::CLOSED, function (CircuitBreakerState $currentState): CircuitBreakerState {
            $this->metrics->reset();

            return new ClosedState($this);
        });
    }

    /**
     * 转入 FORCED_OPEN 状态.
     */
    public function transitionToForcedOpenState(): void
    {
        $this->stateTransition(State::FORCED_OPEN, function (CircuitBreakerState $currentState): CircuitBreakerState {
            return new ForcedOpenState($this, $currentState->attempts() + 1);
        });
    }

    /**
     * 转入 DISABLED 状态.
     */
    public function transitionToDisabledState(): void
    {
        $this->stateTransition(State::DISABLED, function (CircuitBreakerState $currentState): CircuitBreakerState {
            return new DisabledState();
        });
    }

    private function createHalfOpenState(int $attempts = 0): HalfOpenState
    {
        return new HalfOpenState($this, $attempts + 1, $this->halfStateMetrics, $this->permittedNumberOfCallsInHalfOpenState);
    }

    private function resetPermittedNumberOfCallsInHalfOpenState(): void
    {
        $this->permittedNumberOfCallsInHalfOpenState->set($this->config->getPermittedNumberOfCallsInHalfOpenState());
    }

    /**
     * 从状态存储恢复 attempts；未存储时按第一次尝试（1）处理.
     */
    private function restoreAttempts(): int
    {
        return max(1, $this->stateStore->getAttempts($this->name));
    }
}
