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
     */
    private function createConfig(string $name): CircuitBreakerConfig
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
     * @param string $key   配置键
     * @param mixed  $value 配置值
     */
    private function applyOption(CircuitBreakerConfigBuilder $builder, string $key, mixed $value): void
    {
        $name = strtolower(str_replace(['_', '-'], '', $key));
        switch ($name) {
            case 'failureratethreshold':
                if (is_numeric($value)) {
                    $builder->setFailureRateThreshold((float) $value);
                }
                break;
            case 'slowcallratethreshold':
                if (is_numeric($value)) {
                    $builder->setSlowCallRateThreshold((float) $value);
                }
                break;
            case 'slowcalldurationthreshold':
                if (is_numeric($value)) {
                    $builder->setSlowCallDurationThreshold((int) $value);
                }
                break;
            case 'permittednumberofcallsinhalfopenstate':
                if (is_numeric($value)) {
                    $builder->setPermittedNumberOfCallsInHalfOpenState((int) $value);
                }
                break;
            case 'maxwaitdurationinhalfopenstate':
                if (is_numeric($value)) {
                    $builder->setMaxWaitDurationInHalfOpenState((int) $value);
                }
                break;
            case 'slidingwindowtype':
                if (is_string($value)) {
                    $type = match (strtoupper($value)) {
                        'TIME_BASED' => SlideWindowType::TIME_BASED,
                        'COUNT_BASED' => SlideWindowType::COUNT_BASED,
                        default => null,
                    };
                    if (null !== $type) {
                        $builder->setSlidingWindowType($type);
                    }
                }
                break;
            case 'slidingwindowsize':
                if (is_numeric($value)) {
                    $builder->setSlidingWindowSize((int) $value);
                }
                break;
            case 'minimumnumberofcalls':
                if (is_numeric($value)) {
                    $builder->setMinimumNumberOfCalls((int) $value);
                }
                break;
            case 'waitintervalinopenstate':
                if (is_numeric($value)) {
                    $builder->setWaitIntervalInOpenState((int) $value);
                }
                break;
            case 'ignoreexceptions':
                if (is_array($value)) {
                    $builder->setIgnoreExceptions($this->toStringList($value));
                }
                break;
            case 'recordexceptions':
                if (is_array($value)) {
                    $builder->setRecordExceptions($this->toStringList($value));
                }
                break;
            default:
                // 未识别的配置项直接忽略
                break;
        }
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
