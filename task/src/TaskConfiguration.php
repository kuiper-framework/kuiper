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
use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\attribute\Configuration;
use kuiper\di\ComponentCollection;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;

use kuiper\logger\LoggerFactoryInterface;
use kuiper\runtime\SwooleServerExtension;
use kuiper\task\attribute\TaskProcessor;
use kuiper\task\swoole\Queue;
use kuiper\task\swoole\SwooleServerRegistry;
use kuiper\task\swoole\SwooleTaskServerExtension;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Swoole\Server as SwooleServer;

/**
 * task 组件装配.
 *
 * 向后兼容红线：`SWOOLE_TASK_WORKER_NUM` 默认 0——此时不注册任何
 * 容器定义，行为与未安装本组件完全一致（Runtime 探测不到
 * SwooleServerExtension，runner 也不会挂 task 回调）。
 * 显式启用（>0）后才装配任务队列、事件桥接与 Swoole 扩展点。
 *
 * 未安装 ext-swoole 时本配置整体跳过（ConditionalOnClass），
 * 与 0.9「依赖缺失整体不装配」的组件哲学一致.
 */
#[Configuration]
#[ConditionalOnClass(SwooleServer::class)]
class TaskConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;

    /**
     * task worker 进程数；0（默认）表示不启用 task 体系.
     */
    public const ENV_TASK_WORKER_NUM = 'SWOOLE_TASK_WORKER_NUM';

    public function getDefinitions(): array
    {
        $taskWorkerNum = (int) env(self::ENV_TASK_WORKER_NUM, '0');
        if ($taskWorkerNum <= 0) {
            return [];
        }
        // 二期驱动选择：显式 TASK_DRIVER=file 时 swoole 驱动让位
        // （任务投递走进程文件队列，由独立的 task-worker 命令消费；
        // 未设置 TASK_DRIVER 时 swoole 模式默认仍走本配置，一期行为不变）
        if (TaskDrivers::DRIVER_SWOOLE !== TaskDrivers::resolve()) {
            return [];
        }

        // TaskEventListener 经 application.listeners 通道挂进事件总线
        // （与 otel 包的 FlushTelemetryOnRequest 同模式）；未安装 kuiper/event
        // 时无人消费该配置，不影响投递侧（SwooleTaskServerExtension 会兜底直调）
        $listeners = (array) $this->config->get('application.listeners', []);
        if (!in_array(TaskEventListener::class, $listeners, true)) {
            $listeners[] = TaskEventListener::class;
            $this->config->set('application.listeners', $listeners);
        }

        return [
            QueueInterface::class => factory([$this, 'createQueue']),
            // 同一 Queue 实例充当分发器（与 v0.8 一致）
            DispatcherInterface::class => get(QueueInterface::class),
            SwooleServerExtension::class => factory([$this, 'createSwooleTaskServerExtension']),
        ];
    }

    /**
     * 任务队列 bean：server 实例在 worker 进程 onWorkerStart 后由
     * SwooleServerRegistry 登记（bean 惰性构建，首次 put/get 时才解析）.
     */
    #[Bean]
    public function createQueue(ContainerInterface $container): Queue
    {
        $queue = new Queue(SwooleServerRegistry::getServer());
        $queue->setContainer($container);
        $logger = $this->resolveQueueLogger($container);
        $queue->setLogger($logger);

        // 扫描 #[TaskProcessor] 标注，批量注册任务 → 处理器分发表；
        // 处理器按 bean 名惰性解析，Queue 构建期无容器依赖
        foreach (ComponentCollection::getComponents(TaskProcessor::class) as $component) {
            /** @var TaskProcessor $attribute */
            $attribute = $component->getComponentAttribute();
            $queue->registerProcessor($component->getComponentClass()->getName(), $attribute->getName());
        }

        // 装配期能力日志：驱动选择透明化（能力矩阵见组件文档）
        $logger->notice('[Queue] task driver swoole ready', [
            'capabilities' => $queue->capabilities()->describe(),
        ]);

        return $queue;
    }

    private function resolveQueueLogger(ContainerInterface $container): LoggerInterface
    {
        if ($container->has(LoggerFactoryInterface::class)) {
            /** @var LoggerFactoryInterface $loggerFactory */
            $loggerFactory = $container->get(LoggerFactoryInterface::class);

            return $loggerFactory->create(Queue::class);
        }
        if ($container->has(LoggerInterface::class)) {
            /** @var LoggerInterface $logger */
            $logger = $container->get(LoggerInterface::class);

            return $logger;
        }

        return new NullLogger();
    }

    #[Bean]
    public function createSwooleTaskServerExtension(ContainerInterface $container): SwooleTaskServerExtension
    {
        $taskWorkerNum = (int) env(self::ENV_TASK_WORKER_NUM, '0');

        return new SwooleTaskServerExtension($taskWorkerNum, $container);
    }
}
