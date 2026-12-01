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

namespace kuiper\resilience;

use function DI\autowire;
use function DI\factory;

use kuiper\di\attribute\Configuration;
use kuiper\di\ContainerBuilderAwareTrait;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;
use kuiper\helper\ConfigInterface;
use kuiper\resilience\circuitbreaker\CircuitBreakerFactory;
use kuiper\resilience\circuitbreaker\CircuitBreakerFactoryImpl;
use kuiper\resilience\circuitbreaker\InMemoryStateStore;
use kuiper\resilience\circuitbreaker\StateStore;
use kuiper\resilience\circuitbreaker\SwooleTableStateStore;
use kuiper\resilience\core\Clock;
use kuiper\resilience\core\CounterFactory;
use kuiper\resilience\core\MetricsFactory;
use kuiper\resilience\core\MetricsFactoryImpl;
use kuiper\resilience\core\SimpleClock;
use kuiper\resilience\core\SimpleCounterFactory;
use kuiper\resilience\core\SwooleCoroutineClock;
use kuiper\resilience\retry\RetryFactory;
use kuiper\resilience\retry\RetryFactoryImpl;
use Psr\Container\ContainerInterface;

/**
 * 弹性组件（熔断器 / 重试）的容器装配.
 *
 * 注册六个 Bean：CounterFactory、StateStore、Clock、MetricsFactory、
 * CircuitBreakerFactory、RetryFactory。
 *
 * 配置项：
 *  - `application.resilience.circuitbreaker`：熔断器配置，详见
 *    {@see circuitbreaker\CircuitBreakerConfigBuilder}；
 *  - `application.resilience.retry`：重试配置，详见
 *    {@see retry\RetryConfigBuilder}。
 *
 * StateStore 的默认实现按环境选择：有 Swoole 时用 {@see SwooleTableStateStore}
 * （同一进程内的多个 worker 共享熔断状态），否则用 {@see InMemoryStateStore}。
 * 需要跨机器共享时，自行注册 {@see circuitbreaker\RedisStateStore}。
 */
#[Configuration]
class ResilienceConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;
    use ContainerBuilderAwareTrait;

    /**
     * @return array<mixed>
     */
    public function getDefinitions(): array
    {
        $this->mergeConfig();

        return [
            CounterFactory::class => autowire(SimpleCounterFactory::class),
            StateStore::class => factory(function (ContainerInterface $container): StateStore {
                if (class_exists(\Swoole\Table::class)) {
                    $store = $container->get(SwooleTableStateStore::class);
                    if ($store instanceof StateStore) {
                        return $store;
                    }
                }

                $store = $container->get(InMemoryStateStore::class);

                return $store instanceof StateStore ? $store : new InMemoryStateStore();
            }),
            // 有 Swoole 协程时使用协程版时钟，重试退避的 sleep 只让出当前协程；
            // 否则 usleep 会阻塞整个 worker
            Clock::class => class_exists(\Swoole\Coroutine::class)
                ? autowire(SwooleCoroutineClock::class)
                : autowire(SimpleClock::class),
            MetricsFactory::class => autowire(MetricsFactoryImpl::class),
            // 两个工厂从 ConfigInterface 里按段读取配置：
            // 熔断器读 application.resilience.circuitbreaker，重试读 application.resilience.retry
            CircuitBreakerFactory::class => autowire(CircuitBreakerFactoryImpl::class)
                ->constructorParameter('config', factory(function (ContainerInterface $container): ?ConfigInterface {
                    $resolved = $container->get(ConfigInterface::class);

                    return $resolved instanceof ConfigInterface ? $resolved : null;
                })),
            RetryFactory::class => autowire(RetryFactoryImpl::class)
                ->constructorParameter('options', []),
        ];
    }

    /**
     * 合并默认配置.
     *
     * 业务异常（RpcResponseException）与参数错误默认不计入熔断失败、
     * 也不触发重试——它们属于"请求本身有问题"，重试没有意义。
     */
    private function mergeConfig(): void
    {
        $ignoreExceptions = [
            \kuiper\rpc\exception\RpcResponseException::class,
            \InvalidArgumentException::class,
        ];

        $this->config->mergeWhenAbsent([
            'application' => [
                'resilience' => [
                    'circuitbreaker' => [
                        'default' => [
                            'ignore_exceptions' => $ignoreExceptions,
                        ],
                    ],
                    'retry' => [
                        'default' => [
                            'ignore_exceptions' => $ignoreExceptions,
                        ],
                    ],
                ],
            ],
        ]);
    }
}
