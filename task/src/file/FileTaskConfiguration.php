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

namespace kuiper\task\file;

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
use kuiper\task\QueueInterface;
use kuiper\task\TaskDrivers;
use kuiper\task\TaskEventListener;
use kuiper\task\telemetry\TaskTelemetry;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * 进程文件驱动装配.
 *
 * {@see TaskDrivers} 解析为 `file` 时接管 QueueInterface：
 * php / frankenphp 模式，或 swoole 模式未启用 task worker
 * （SWOOLE_TASK_WORKER_NUM<=0）的默认形态；env `TASK_DRIVER=file`
 * 可在 swoole 模式下强制覆盖 swoole 驱动（此时由独立的 task-worker
 * 命令进程消费，SwooleServerExtension 不注册、server 不开 task worker）.
 *
 * 解析为 `swoole` 时零定义——swoole 驱动由 {@see TaskConfiguration} 装配，
 * 两配置类恰好互补、互不重叠.
 */
#[Configuration]
class FileTaskConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;

    /**
     * 任务队列目录配置键；默认 `{application.base_path}/runtime/task-queue`.
     */
    public const CONFIG_QUEUE_PATH = 'application.task.queue_path';

    /**
     * 队列目录环境变量覆盖（优先于配置键）.
     */
    public const ENV_TASK_QUEUE_PATH = 'TASK_QUEUE_PATH';

    public function getDefinitions(): array
    {
        if (TaskDrivers::DRIVER_FILE !== TaskDrivers::resolve()) {
            return [];
        }

        // TaskEventListener 经 application.listeners 通道挂进事件总线，
        // 消费侧走事件总线时应用可挂 TaskEvent 监听器前置拦截
        // （与 swoole 驱动 TaskConfiguration 同模式）
        $listeners = (array) $this->config->get('application.listeners', []);
        if (!in_array(TaskEventListener::class, $listeners, true)) {
            $listeners[] = TaskEventListener::class;
            $this->config->set('application.listeners', $listeners);
        }

        return [
            QueueInterface::class => factory([$this, 'createFileQueue']),
            // 同一 FileQueue 实例充当分发器与消费者
            DispatcherInterface::class => get(QueueInterface::class),
            ConsumerInterface::class => get(QueueInterface::class),
        ];
    }

    /**
     * 任务队列 bean：容器引用惰性设置（消费侧经事件总线分发时才需要，
     * 避免 FileQueue ↔ 事件总线 ↔ TaskEventListener 的装配循环）.
     */
    #[Bean]
    public function createFileQueue(ContainerInterface $container): FileQueue
    {
        $queuePath = $this->resolveQueuePath();
        // TaskTelemetry::create() 按 class_exists 探测 kuiper/otel（suggest
        // 可选依赖）——未安装时 null，驱动内全部调用零开销
        $queue = new FileQueue($queuePath, null, TaskTelemetry::create());
        $queue->setContainer($container);
        $logger = $this->resolveQueueLogger($container);
        $queue->setLogger($logger);

        // 扫描 #[TaskProcessor] 标注，批量注册任务 → 处理器分发表
        // （与 swoole 驱动同一套处理器体系）
        foreach (ComponentCollection::getComponents(TaskProcessor::class) as $component) {
            /** @var TaskProcessor $attribute */
            $attribute = $component->getComponentAttribute();
            $queue->registerProcessor($component->getComponentClass()->getName(), $attribute->getName());
        }

        // 装配期能力日志：驱动选择透明化（能力矩阵见组件文档）
        $logger->notice('[FileQueue] task driver file ready', [
            'queue_path' => $queuePath,
            'capabilities' => $queue->capabilities()->describe(),
        ]);

        return $queue;
    }

    private function resolveQueuePath(): string
    {
        $path = env(self::ENV_TASK_QUEUE_PATH);
        if (\is_string($path) && '' !== $path) {
            return $path;
        }
        $configured = $this->config->get(self::CONFIG_QUEUE_PATH);
        if (\is_string($configured) && '' !== $configured) {
            return $configured;
        }
        $basePath = $this->config->get('application.base_path');
        if (\is_string($basePath) && '' !== $basePath) {
            return $basePath.'/runtime/task-queue';
        }

        throw new \RuntimeException('Cannot resolve task queue path: set '.self::CONFIG_QUEUE_PATH.' or '.self::ENV_TASK_QUEUE_PATH);
    }

    private function resolveQueueLogger(ContainerInterface $container): LoggerInterface
    {
        if ($container->has(LoggerFactoryInterface::class)) {
            /** @var LoggerFactoryInterface $loggerFactory */
            $loggerFactory = $container->get(LoggerFactoryInterface::class);

            return $loggerFactory->create(FileQueue::class);
        }
        if ($container->has(LoggerInterface::class)) {
            /** @var LoggerInterface $logger */
            $logger = $container->get(LoggerInterface::class);

            return $logger;
        }

        return new NullLogger();
    }
}
