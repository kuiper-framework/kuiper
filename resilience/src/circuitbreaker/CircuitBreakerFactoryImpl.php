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

use kuiper\helper\ConfigInterface;
use kuiper\resilience\core\Clock;
use kuiper\resilience\core\CounterFactory;
use kuiper\resilience\core\MetricsFactory;
use kuiper\resilience\core\SimpleClock;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * 熔断器工厂实现.
 *
 * 每个名称只创建并缓存一个熔断器实例，配置从
 * `application.resilience.circuitbreaker` 读取，格式如下：
 *
 *     application:
 *       resilience:
 *         circuitbreaker:
 *           default:            # 所有熔断器的默认配置
 *             failure_rate_threshold: 50
 *           my-service:         # 指定熔断器的覆盖配置
 *             minimum_number_of_calls: 10
 */
class CircuitBreakerFactoryImpl implements CircuitBreakerFactory
{
    public const CONFIG_KEY = 'application.resilience.circuitbreaker';

    private readonly Clock $clock;

    /**
     * 已经创建的熔断器，按名称缓存.
     *
     * @var array<string, CircuitBreaker>
     */
    private array $circuitBreakerList = [];

    /**
     * CircuitBreakerFactoryImpl constructor.
     *
     * @param StateStore               $stateStore      熔断器状态存储
     * @param CounterFactory           $counterFactory  计数器工厂
     * @param MetricsFactory           $metricsFactory  指标工厂
     * @param EventDispatcherInterface $eventDispatcher 事件分发器
     * @param ConfigInterface|null     $config          应用配置，未提供时使用默认配置
     * @param Clock|null               $clock           时间源，默认使用 SimpleClock；
     *                                                  Swoole 协程环境应注入协程版
     *                                                  {@see \kuiper\resilience\core\SwooleCoroutineClock}
     *                                                  避免阻塞整个 worker
     */
    public function __construct(
        private readonly StateStore $stateStore,
        private readonly CounterFactory $counterFactory,
        private readonly MetricsFactory $metricsFactory,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ?ConfigInterface $config = null,
        ?Clock $clock = null,
    ) {
        $this->clock = $clock ?? new SimpleClock();
    }

    /**
     * {@inheritDoc}
     */
    public function create(string $name): CircuitBreaker
    {
        if (!isset($this->circuitBreakerList[$name])) {
            $this->circuitBreakerList[$name] = $this->newInstance($name);
        }

        return $this->circuitBreakerList[$name];
    }

    /**
     * 获取所有已经创建的熔断器.
     *
     * @return array<string, CircuitBreaker>
     */
    public function getCircuitBreakerList(): array
    {
        return $this->circuitBreakerList;
    }

    /**
     * 创建一个新的熔断器实例.
     */
    public function newInstance(string $name): CircuitBreaker
    {
        $circuitBreaker = new CircuitBreakerImpl(
            $name,
            $this->createConfig($name),
            $this->clock,
            $this->stateStore,
            $this->counterFactory,
            $this->metricsFactory
        );
        $circuitBreaker->setEventDispatcher($this->eventDispatcher);

        return $circuitBreaker;
    }

    /**
     * 按名称构建熔断器配置.
     *
     * 可见性与 {@see \kuiper\resilience\retry\RetryFactoryImpl::createConfig()} 一致，
     * 便于子类 / 测试按名称读取解析后的配置。
     */
    public function createConfig(string $name): CircuitBreakerConfig
    {
        $options = $this->getOptions($name);
        if (empty($options)) {
            return CircuitBreakerConfig::ofDefaults();
        }
        $configBuilder = CircuitBreakerConfig::builder();
        foreach ($options as $key => $value) {
            $this->applyOption($configBuilder, $key, $value);
        }

        return $configBuilder->build();
    }

    /**
     * 合并 default 配置与指定名称的配置.
     *
     * @return array<string, mixed>
     */
    private function getOptions(string $name): array
    {
        $options = $this->config?->get(self::CONFIG_KEY);
        if (!is_array($options)) {
            return [];
        }
        $default = $options['default'] ?? [];
        $named = $options[$name] ?? [];
        if (!is_array($default)) {
            $default = [];
        }
        if (!is_array($named)) {
            $named = [];
        }

        return array_merge($default, $named);
    }

    /**
     * 将配置项设置到构建器上，配置键支持下划线与驼峰两种写法.
     *
     * 边界上的外部配置必须校验：未识别的键或非法的值直接抛出
     * {@see \InvalidArgumentException}，避免 `failure_rate_treshold` 这类
     * 拼写错误让熔断器静默使用默认阈值。
     *
     * @param string $key   配置键
     * @param mixed  $value 配置值
     */
    private function applyOption(CircuitBreakerConfigBuilder $builder, string $key, mixed $value): void
    {
        switch (strtolower(str_replace(['_', '-'], '', $key))) {
            case 'failureratethreshold':
                $builder->setFailureRateThreshold($this->requireNumber($key, $value));
                break;
            case 'slowcallratethreshold':
                $builder->setSlowCallRateThreshold($this->requireNumber($key, $value));
                break;
            case 'slowcalldurationthreshold':
                $builder->setSlowCallDurationThreshold($this->requireInt($key, $value));
                break;
            case 'permittednumberofcallsinhalfopenstate':
                $builder->setPermittedNumberOfCallsInHalfOpenState($this->requireInt($key, $value));
                break;
            case 'maxwaitdurationinhalfopenstate':
                // setter 已标记 @deprecated：配置键保留解析，避免旧配置直接报错
                $builder->setMaxWaitDurationInHalfOpenState($this->requireInt($key, $value));
                break;
            case 'slidingwindowtype':
                $builder->setSlidingWindowType($this->requireWindowType($key, $value));
                break;
            case 'slidingwindowsize':
                $builder->setSlidingWindowSize($this->requireInt($key, $value));
                break;
            case 'minimumnumberofcalls':
                $builder->setMinimumNumberOfCalls($this->requireInt($key, $value));
                break;
            case 'waitintervalinopenstate':
                $builder->setWaitIntervalInOpenState($this->requireInt($key, $value));
                break;
            case 'ignoreexceptions':
                $builder->setIgnoreExceptions($this->toStringList($this->requireList($key, $value)));
                break;
            case 'recordexceptions':
                $builder->setRecordExceptions($this->toStringList($this->requireList($key, $value)));
                break;
            default:
                throw new \InvalidArgumentException(sprintf('Unknown circuit breaker option "%s" in %s, supported options: failure_rate_threshold, slow_call_rate_threshold, slow_call_duration_threshold, permitted_number_of_calls_in_half_open_state, max_wait_duration_in_half_open_state, sliding_window_type, sliding_window_size, minimum_number_of_calls, wait_interval_in_open_state, ignore_exceptions, record_exceptions', $key, self::CONFIG_KEY));
        }
    }

    private function requireNumber(string $key, mixed $value): float
    {
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException(sprintf('Option "%s" expects a number, got %s', $key, get_debug_type($value)));
        }

        return (float) $value;
    }

    private function requireInt(string $key, mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException(sprintf('Option "%s" expects an integer, got %s', $key, get_debug_type($value)));
        }

        return (int) $value;
    }

    /**
     * @return array<mixed>
     */
    private function requireList(string $key, mixed $value): array
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException(sprintf('Option "%s" expects an array, got %s', $key, get_debug_type($value)));
        }

        return $value;
    }

    private function requireWindowType(string $key, mixed $value): SlideWindowType
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException(sprintf('Option "%s" expects a string, got %s', $key, get_debug_type($value)));
        }

        return match (strtoupper($value)) {
            'TIME_BASED' => SlideWindowType::TIME_BASED,
            'COUNT_BASED' => SlideWindowType::COUNT_BASED,
            default => throw new \InvalidArgumentException(sprintf('Option "%s" expects TIME_BASED or COUNT_BASED, got "%s"', $key, $value)),
        };
    }

    /**
     * 将配置数组转换为字符串列表，跳过无法转换为字符串的值.
     *
     * @param array<mixed> $items
     *
     * @return string[]
     */
    private function toStringList(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                $result[] = $item;
            } elseif (is_int($item) || is_float($item)) {
                $result[] = (string) $item;
            }
        }

        return $result;
    }
}
