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

namespace kuiper\task\beanstalk;

use function DI\factory;
use function DI\get;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;
use kuiper\di\ComponentCollection;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;

use kuiper\logger\LoggerFactoryInterface;
use kuiper\task\attribute\TaskProcessor;
use kuiper\task\ConsumerInterface;
use kuiper\task\DispatcherInterface;
use kuiper\task\PutOptions;
use kuiper\task\QueueInterface;
use kuiper\task\QueueStatInterface;
use kuiper\task\TaskDrivers;
use kuiper\task\TaskEventListener;
use kuiper\task\telemetry\TaskTelemetry;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * beanstalkd 驱动装配.
 *
 * {@see TaskDrivers} 解析为 `beanstalkd` 时接管 QueueInterface：
 * env `TASK_DRIVER=beanstalkd` 显式启用（独立中间件，与 SERVER_MODE
 * 无关）；投递走 HTTP worker / 消费走 task-worker 命令进程.
 *
 * 端点来源（优先级从高到低，多端点启用投递端故障转移）：
 *  1. env `TASK_BEANSTALK_SRV_NAME`：DNS SRV 记录名（k8s headless
 *     service），启动期解析端点列表（CoreDNS 尾点处理、按
 *     TASK_BEANSTALK_PORT 过滤）；解析为空 fail-fast；
 *  2. env `TASK_BEANSTALK_ENDPOINTS`：逗号分隔 `host:port` 列表；
 *  3. env `TASK_BEANSTALK_HOST`/`TASK_BEANSTALK_PORT`：单端点（默认）.
 *
 * 依赖策略：pda/pheanstalk 在包 composer.json 里是 suggest（0.9
 * 「依赖缺失不装配」哲学）——但显式选了 `TASK_DRIVER=beanstalkd`
 * 属配置承诺，pheanstalk 缺失时装配期抛异常指引安装，而不是
 * 静默零定义让运行期才报 no entry.
 *
 * 解析为其他驱动时零定义——swoole 驱动由 {@see TaskConfiguration}
 * 装配、文件驱动由 {@see \kuiper\task\file\FileTaskConfiguration} 装配，三配置类
 * 按驱动解析结果恰好互补、互不重叠.
 */
#[Configuration]
class BeanstalkTaskConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;

    /**
     * beanstalkd 服务地址环境变量（默认 127.0.0.1）.
     */
    public const ENV_BEANSTALK_HOST = 'TASK_BEANSTALK_HOST';

    /**
     * beanstalkd 服务端口环境变量（默认 11300）.
     */
    public const ENV_BEANSTALK_PORT = 'TASK_BEANSTALK_PORT';

    /**
     * 默认 tube 环境变量（默认 default；put 期可用 PutOptions::tube 覆盖）.
     */
    public const ENV_BEANSTALK_TUBE = 'TASK_BEANSTALK_TUBE';

    /**
     * 多端点故障转移候选列表环境变量：逗号分隔 `host:port`
     * （SRV 未配置时生效；主端点仍取 TASK_BEANSTALK_HOST/PORT，候选追加其后）.
     */
    public const ENV_BEANSTALK_ENDPOINTS = 'TASK_BEANSTALK_ENDPOINTS';

    /**
     * DNS SRV 记录名环境变量（k8s headless service）：
     * 设置时启动期解析端点列表（多端点故障转移的动态来源）.
     */
    public const ENV_BEANSTALK_SRV_NAME = 'TASK_BEANSTALK_SRV_NAME';

    /**
     * 普通异常失败策略环境变量：`bury`（默认，毒任务兜底）或
     * `retry`（{@see FailRetry} 指数退避，照 job-queue FailStrategy）.
     */
    public const ENV_BEANSTALK_FAIL_STRATEGY = 'TASK_BEANSTALK_FAIL_STRATEGY';

    /**
     * retry 策略的最大额外重试次数（releases 计数超过它才 bury，默认 5）.
     */
    public const ENV_BEANSTALK_MAX_FAILURE_RETRIES = 'TASK_BEANSTALK_MAX_FAILURE_RETRIES';

    public function getDefinitions(): array
    {
        if (TaskDrivers::DRIVER_BEANSTALKD !== TaskDrivers::resolve()) {
            return [];
        }
        if (!class_exists(\Pheanstalk\Pheanstalk::class)) {
            throw new \InvalidArgumentException('TASK_DRIVER=beanstalkd requires pda/pheanstalk: run "composer require pda/pheanstalk"');
        }

        // TaskEventListener 经 application.listeners 通道挂进事件总线，
        // 消费侧走事件总线时应用可挂 TaskEvent 监听器前置拦截
        // （与文件 / swoole 驱动同模式）
        $listeners = (array) $this->config->get('application.listeners', []);
        if (!in_array(TaskEventListener::class, $listeners, true)) {
            $listeners[] = TaskEventListener::class;
            $this->config->set('application.listeners', $listeners);
        }

        return [
            QueueInterface::class => factory([$this, 'createBeanstalkQueue']),
            // 同一 BeanstalkQueue 实例充当分发器、消费者与状态查询
            DispatcherInterface::class => get(QueueInterface::class),
            ConsumerInterface::class => get(QueueInterface::class),
            QueueStatInterface::class => get(QueueInterface::class),
        ];
    }

    /**
     * beanstalkd 队列 bean：端点解析（SRV / 多端点列表 / 单端点）+ 惰性连接.
     */
    #[Bean]
    public function createBeanstalkQueue(ContainerInterface $container): BeanstalkQueue
    {
        $endpoints = $this->resolveEndpoints();
        $tube = $this->resolveTube();

        $queue = BeanstalkQueue::create($endpoints, $tube, 5, $this->resolveFailRetry(), TaskTelemetry::create());
        $queue->setContainer($container);
        $logger = $this->resolveQueueLogger($container);
        $queue->setLogger($logger);

        // 扫描 #[TaskProcessor] 标注，批量注册任务 → 处理器分发表
        // （与文件 / swoole 驱动同一套处理器体系）
        foreach (ComponentCollection::getComponents(TaskProcessor::class) as $component) {
            /** @var TaskProcessor $attribute */
            $attribute = $component->getComponentAttribute();
            $queue->registerProcessor($component->getComponentClass()->getName(), $attribute->getName());
        }

        // 装配期能力日志：驱动选择透明化（能力矩阵见组件文档）
        $logger->notice('[BeanstalkQueue] task driver beanstalkd ready', [
            'endpoints' => array_map(static fn (array $endpoint): string => $endpoint['host'].':'.$endpoint['port'], $endpoints),
            'tube' => $tube,
            'capabilities' => $queue->capabilities()->describe(),
        ]);

        return $queue;
    }

    /**
     * 端点解析：SRV（动态）> ENDPOINTS 列表 > HOST/PORT 单端点.
     *
     * @return array<int, array{host: string, port: int}>
     */
    private function resolveEndpoints(): array
    {
        $srvName = env(self::ENV_BEANSTALK_SRV_NAME);
        if (\is_string($srvName) && '' !== $srvName) {
            $endpoints = (new SrvEndpointResolver($srvName, $this->resolvePort()))->resolve();
            if ([] === $endpoints) {
                // 启动期解析为空明确失败（容器非零退出重启），而不是静默
                // 单端点兜底掩盖 SRV 配置错误
                throw new \RuntimeException(sprintf('SRV endpoint resolution for %s (env %s) returned no endpoints', $srvName, self::ENV_BEANSTALK_SRV_NAME));
            }

            return $endpoints;
        }

        $endpointsEnv = env(self::ENV_BEANSTALK_ENDPOINTS);
        if (\is_string($endpointsEnv) && '' !== trim($endpointsEnv)) {
            $endpoints = [];
            foreach (explode(',', $endpointsEnv) as $endpoint) {
                $parts = explode(':', trim($endpoint));
                if (2 !== \count($parts) || '' === $parts[0] || (int) $parts[1] <= 0) {
                    throw new \InvalidArgumentException(sprintf('Invalid %s "%s": expected comma-separated host:port list', self::ENV_BEANSTALK_ENDPOINTS, $endpointsEnv));
                }
                $endpoints[] = ['host' => $parts[0], 'port' => (int) $parts[1]];
            }

            return $endpoints;
        }

        return [['host' => $this->resolveHost(), 'port' => $this->resolvePort()]];
    }

    /**
     * 普通异常失败策略：env TASK_BEANSTALK_FAIL_STRATEGY=retry 时启用
     * {@see FailRetry}（默认 bury 保持现状）；退避基数/上限不暴露 env
     * （用生产验证过的默认 15s 起、1h 封顶）.
     */
    private function resolveFailRetry(): ?FailRetry
    {
        $strategy = env(self::ENV_BEANSTALK_FAIL_STRATEGY);
        if (!\is_string($strategy) || 'retry' !== strtolower($strategy)) {
            return null;
        }
        $maxRetries = env(self::ENV_BEANSTALK_MAX_FAILURE_RETRIES);
        $maxRetries = \is_string($maxRetries) && '' !== $maxRetries && (int) $maxRetries > 0 ? (int) $maxRetries : 5;

        return new FailRetry(maxRetries: $maxRetries);
    }

    private function resolveHost(): string
    {
        $host = env(self::ENV_BEANSTALK_HOST);
        if (\is_string($host) && '' !== $host) {
            return $host;
        }

        return '127.0.0.1';
    }

    private function resolvePort(): int
    {
        $port = env(self::ENV_BEANSTALK_PORT);
        if (\is_string($port) && '' !== $port && (int) $port > 0) {
            return (int) $port;
        }

        return 11300;
    }

    private function resolveTube(): string
    {
        $tube = env(self::ENV_BEANSTALK_TUBE);
        if (\is_string($tube) && '' !== $tube) {
            return $tube;
        }

        return PutOptions::DEFAULT_TUBE;
    }

    private function resolveQueueLogger(ContainerInterface $container): LoggerInterface
    {
        if ($container->has(LoggerFactoryInterface::class)) {
            /** @var LoggerFactoryInterface $loggerFactory */
            $loggerFactory = $container->get(LoggerFactoryInterface::class);

            return $loggerFactory->create(BeanstalkQueue::class);
        }
        if ($container->has(LoggerInterface::class)) {
            /** @var LoggerInterface $logger */
            $logger = $container->get(LoggerInterface::class);

            return $logger;
        }

        return new NullLogger();
    }
}
