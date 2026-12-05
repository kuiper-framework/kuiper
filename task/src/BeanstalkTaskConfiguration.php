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

namespace kuiper\task;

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
 * 依赖策略：pda/pheanstalk 在包 composer.json 里是 suggest（0.9
 * 「依赖缺失不装配」哲学）——但显式选了 `TASK_DRIVER=beanstalkd`
 * 属配置承诺，pheanstalk 缺失时装配期抛异常指引安装，而不是
 * 静默零定义让运行期才报 no entry.
 *
 * 解析为其他驱动时零定义——swoole 驱动由 {@see TaskConfiguration}
 * 装配、文件驱动由 {@see FileTaskConfiguration} 装配，三配置类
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
     * beanstalkd 队列 bean：单端点配置（host/port/tube）+ 惰性连接.
     */
    #[Bean]
    public function createBeanstalkQueue(ContainerInterface $container): BeanstalkQueue
    {
        $host = $this->resolveHost();
        $port = $this->resolvePort();
        $tube = $this->resolveTube();

        $queue = new BeanstalkQueue($host, $port, $tube);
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
            'endpoint' => $host.':'.$port,
            'tube' => $tube,
            'capabilities' => $queue->capabilities()->describe(),
        ]);

        return $queue;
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
