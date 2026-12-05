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

namespace kuiper\task\consumer;

use function DI\factory;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;
use kuiper\di\DefinitionConfiguration;

use function kuiper\helper\env;

use kuiper\task\beanstalk\BeanstalkConsumerFactory;
use kuiper\task\beanstalk\BeanstalkTaskConfiguration;
use kuiper\task\beanstalk\FailRetry;
use kuiper\task\beanstalk\SrvEndpointResolver;
use kuiper\task\TaskDrivers;
use kuiper\task\telemetry\TaskTelemetry;
use Psr\Container\ContainerInterface;

/**
 * 消费编排池装配（多进程 worker 池，beanstalkd 驱动）.
 *
 * 端点来源与 beanstalkd 驱动一致（{@see BeanstalkTaskConfiguration}）：
 *  - SRV（env TASK_BEANSTALK_SRV_NAME）：动态端点，master 每
 *    TASK_POOL_ENDPOINT_REFRESH_INTERVAL 秒重解析做槽位 diff 自愈；
 *  - 静态列表（env TASK_BEANSTALK_ENDPOINTS）；
 *  - 单端点（env TASK_BEANSTALK_HOST/PORT）.
 *
 * 池参数（env）：
 *  - TASK_POOL_TUBES：`default=2&important=4`（tube 并发，必须含默认 tube）；
 *  - TASK_POOL_MAX_JOB_REQUEST：单 worker 周期重启阈值（默认 1000）；
 *  - TASK_POOL_DRAIN_TIMEOUT：停止时等待 worker 优雅退出上限（默认 10s）；
 *  - TASK_POOL_HEALTH_FILE：健康文件路径（未配置禁用健康检查）；
 *  - TASK_POOL_PID_PATH：pid 文件目录（--stop 需要）；
 *  - TASK_POOL_ENDPOINT_REFRESH_INTERVAL：端点重解析周期（默认 30s）；
 *  - TASK_POOL_SLEEP_INTERVAL：队列空闲轮询间隔（默认 1s）.
 *
 * 非 beanstalkd 驱动时零定义（0.9「依赖/场景缺失不装配」哲学）——
 * `task-worker-pool` 命令此时执行会明确报错提示切换驱动.
 */
#[Configuration]
class TaskPoolConfiguration implements DefinitionConfiguration
{
    public const ENV_POOL_TUBES = 'TASK_POOL_TUBES';

    public const ENV_POOL_MAX_JOB_REQUEST = 'TASK_POOL_MAX_JOB_REQUEST';

    public const ENV_POOL_DRAIN_TIMEOUT = 'TASK_POOL_DRAIN_TIMEOUT';

    public const ENV_POOL_HEALTH_FILE = 'TASK_POOL_HEALTH_FILE';

    public const ENV_POOL_PID_PATH = 'TASK_POOL_PID_PATH';

    public const ENV_POOL_ENDPOINT_REFRESH_INTERVAL = 'TASK_POOL_ENDPOINT_REFRESH_INTERVAL';

    public const ENV_POOL_SLEEP_INTERVAL = 'TASK_POOL_SLEEP_INTERVAL';

    public function getDefinitions(): array
    {
        if (TaskDrivers::DRIVER_BEANSTALKD !== TaskDrivers::resolve()) {
            return [];
        }

        return [
            PoolOption::class => factory([$this, 'createPoolOption']),
            ConsumerFactoryInterface::class => factory([$this, 'createConsumerFactory']),
            TaskConsumerPool::class => factory([$this, 'createPool']),
        ];
    }

    #[Bean]
    public function createPoolOption(): PoolOption
    {
        $option = new PoolOption($this->resolveDefaultTube());
        $option->setEndpoints($this->resolveEndpoints());
        $option->setEndpointResolver($this->resolveEndpointResolver());
        $option->setTubeConfig($this->resolveTubes());
        $option->setMaxJobRequest($this->resolveIntEnv(self::ENV_POOL_MAX_JOB_REQUEST, 1000));
        $option->setDrainTimeout($this->resolveIntEnv(self::ENV_POOL_DRAIN_TIMEOUT, 10));
        $option->setHealthFile($this->resolveStringEnv(self::ENV_POOL_HEALTH_FILE));
        $option->setPidPath($this->resolveStringEnv(self::ENV_POOL_PID_PATH));
        $option->setEndpointRefreshInterval($this->resolveIntEnv(self::ENV_POOL_ENDPOINT_REFRESH_INTERVAL, 30));
        $option->setSleepInterval($this->resolveIntEnv(self::ENV_POOL_SLEEP_INTERVAL, 1));

        return $option;
    }

    #[Bean]
    public function createConsumerFactory(ContainerInterface $container): ConsumerFactoryInterface
    {
        return new BeanstalkConsumerFactory($container, $this->resolveFailRetry(), TaskTelemetry::create());
    }

    #[Bean]
    public function createPool(PoolOption $option, ConsumerFactoryInterface $consumerFactory): TaskConsumerPool
    {
        return new TaskConsumerPool($option, $consumerFactory);
    }

    /**
     * 静态端点列表（SRV 未配置时）：与 beanstalkd 驱动同一套 env 解析.
     *
     * @return array<int, array{host: string, port: int}>
     */
    private function resolveEndpoints(): array
    {
        $endpointsEnv = env(BeanstalkTaskConfiguration::ENV_BEANSTALK_ENDPOINTS);
        if (\is_string($endpointsEnv) && '' !== trim($endpointsEnv)) {
            $endpoints = [];
            foreach (explode(',', $endpointsEnv) as $endpoint) {
                $parts = explode(':', trim($endpoint));
                if (2 !== \count($parts) || '' === $parts[0] || (int) $parts[1] <= 0) {
                    throw new \InvalidArgumentException(sprintf('Invalid %s "%s": expected comma-separated host:port list', BeanstalkTaskConfiguration::ENV_BEANSTALK_ENDPOINTS, $endpointsEnv));
                }
                $endpoints[] = ['host' => $parts[0], 'port' => (int) $parts[1]];
            }

            return $endpoints;
        }

        return [[
            'host' => $this->resolveStringEnv(BeanstalkTaskConfiguration::ENV_BEANSTALK_HOST) ?? '127.0.0.1',
            'port' => $this->resolveIntEnv(BeanstalkTaskConfiguration::ENV_BEANSTALK_PORT, 11300),
        ]];
    }

    private function resolveEndpointResolver(): ?SrvEndpointResolver
    {
        $srvName = env(BeanstalkTaskConfiguration::ENV_BEANSTALK_SRV_NAME);
        if (!\is_string($srvName) || '' === $srvName) {
            return null;
        }

        return new SrvEndpointResolver($srvName, $this->resolveIntEnv(BeanstalkTaskConfiguration::ENV_BEANSTALK_PORT, 11300));
    }

    private function resolveDefaultTube(): string
    {
        return $this->resolveStringEnv(BeanstalkTaskConfiguration::ENV_BEANSTALK_TUBE) ?? \kuiper\task\PutOptions::DEFAULT_TUBE;
    }

    /**
     * tube 并发配置：数字（默认 tube 并发）或 `tube=并发&tube2=并发2`.
     */
    private function resolveTubes(): int|string
    {
        $tubes = env(self::ENV_POOL_TUBES);
        if (\is_string($tubes) && '' !== trim($tubes)) {
            return trim($tubes);
        }
        if (\is_numeric($tubes)) {
            return (int) $tubes;
        }

        return 1;
    }

    private function resolveFailRetry(): ?FailRetry
    {
        $strategy = env(BeanstalkTaskConfiguration::ENV_BEANSTALK_FAIL_STRATEGY);
        if (!\is_string($strategy) || 'retry' !== strtolower($strategy)) {
            return null;
        }
        $maxRetries = $this->resolveIntEnv(BeanstalkTaskConfiguration::ENV_BEANSTALK_MAX_FAILURE_RETRIES, 5);

        return new FailRetry(maxRetries: $maxRetries);
    }

    private function resolveStringEnv(string $key): ?string
    {
        $value = env($key);

        return \is_string($value) && '' !== $value ? $value : null;
    }

    private function resolveIntEnv(string $key, int $default): int
    {
        $value = env($key);
        if (\is_string($value) && '' !== $value && (int) $value > 0) {
            return (int) $value;
        }

        return $default;
    }
}
