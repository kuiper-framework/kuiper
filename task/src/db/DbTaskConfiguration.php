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

namespace kuiper\task\db;

use function DI\factory;
use function DI\get;

use kuiper\db\ConnectionInterface;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;
use kuiper\di\ComponentCollection;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;

use kuiper\logger\LoggerFactoryInterface;
use kuiper\task\attribute\TaskProcessor;
use kuiper\task\command\TaskCleanupCommand;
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
 * db 驱动装配.
 *
 * {@see TaskDrivers} 解析为 `db` 时接管 QueueInterface：env
 * `TASK_DRIVER=db` 显式启用（任务落应用自有数据库，与 SERVER_MODE
 * 无关）；投递走 HTTP worker / 消费走 task-worker 命令进程.
 *
 * 依赖策略：kuiper/db 在包 composer.json 里是 suggest（0.9
 * 「依赖缺失不装配」哲学）——但显式选了 `TASK_DRIVER=db` 属配置承诺，
 * kuiper/db 缺失时装配期抛异常指引安装；连接复用 db 包的
 * {@see ConnectionInterface} bean（应用经 DbConfiguration 装配，
 * 本配置类不建新连接）.
 *
 * 解析为其他驱动时零定义——swoole / file / beanstalkd 三驱动由各自
 * TaskConfiguration 装配，四配置类按驱动解析结果恰好互补、互不重叠.
 */
#[Configuration]
class DbTaskConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;

    /**
     * 队列表名环境变量（默认 kuiper_task；框架不自动建表，DDL 见组件文档）.
     */
    public const ENV_DB_TABLE = 'TASK_DB_TABLE';

    /**
     * 消费的 tube 列表环境变量（逗号分隔，默认 default）.
     */
    public const ENV_DB_TUBES = 'TASK_DB_TUBES';

    /**
     * task-cleanup 命令名（application.commands 注册键）.
     */
    public const CLEANUP_COMMAND = 'task-cleanup';

    public function getDefinitions(): array
    {
        if (TaskDrivers::DRIVER_DB !== TaskDrivers::resolve()) {
            return [];
        }
        if (!interface_exists(ConnectionInterface::class)) {
            throw new \InvalidArgumentException('TASK_DRIVER=db requires kuiper/db: run "composer require kuiper/db"');
        }

        // TaskEventListener 经 application.listeners 通道挂进事件总线，
        // 消费侧走事件总线时应用可挂 TaskEvent 监听器前置拦截
        // （与文件 / beanstalkd / swoole 驱动同模式）
        $listeners = (array) $this->config->get('application.listeners', []);
        if (!in_array(TaskEventListener::class, $listeners, true)) {
            $listeners[] = TaskEventListener::class;
            $this->config->set('application.listeners', $listeners);
        }

        // task-cleanup 命令只在 db 驱动下注册（buried 任务保留策略的
        // 清理 / kick 运维入口；命令 bean 由容器 autowire 构造参数
        // QueueInterface 解析到本驱动的 DbQueue）
        $commands = (array) $this->config->get('application.commands', []);
        if (!isset($commands[self::CLEANUP_COMMAND])) {
            $commands[self::CLEANUP_COMMAND] = TaskCleanupCommand::class;
            $this->config->set('application.commands', $commands);
        }

        return [
            QueueInterface::class => factory([$this, 'createDbQueue']),
            // 同一 DbQueue 实例充当分发器、消费者与状态查询
            DispatcherInterface::class => get(QueueInterface::class),
            ConsumerInterface::class => get(QueueInterface::class),
            QueueStatInterface::class => get(QueueInterface::class),
        ];
    }

    /**
     * db 队列 bean：复用 kuiper/db 的连接 bean + 表名 / tube 配置.
     */
    #[Bean]
    public function createDbQueue(ContainerInterface $container): DbQueue
    {
        if (!$container->has(ConnectionInterface::class)) {
            throw new \InvalidArgumentException('TASK_DRIVER=db requires a kuiper\db\ConnectionInterface bean: enable the kuiper/db DbConfiguration (auto-registered with kuiper/db installed) and configure application.database');
        }
        /** @var ConnectionInterface $connection */
        $connection = $container->get(ConnectionInterface::class);
        $table = $this->resolveTable();
        $tubes = $this->resolveTubes();

        // TaskTelemetry::create() 按 class_exists 探测 kuiper/otel（suggest
        // 可选依赖）——未安装时 null，驱动内全部调用零开销
        $queue = new DbQueue($connection, $table, $tubes, null, TaskTelemetry::create());
        $queue->setContainer($container);
        $logger = $this->resolveQueueLogger($container);
        $queue->setLogger($logger);

        // 扫描 #[TaskProcessor] 标注，批量注册任务 → 处理器分发表
        // （与其他驱动同一套处理器体系）
        foreach (ComponentCollection::getComponents(TaskProcessor::class) as $component) {
            /** @var TaskProcessor $attribute */
            $attribute = $component->getComponentAttribute();
            $queue->registerProcessor($component->getComponentClass()->getName(), $attribute->getName());
        }

        // 装配期能力日志：驱动选择透明化（能力矩阵见组件文档）
        $logger->notice('[DbQueue] task driver db ready', [
            'table' => $table,
            'tubes' => implode(',', $tubes),
            'capabilities' => $queue->capabilities()->describe(),
        ]);

        return $queue;
    }

    /**
     * @return list<string>
     */
    private function resolveTubes(): array
    {
        $tubes = env(self::ENV_DB_TUBES);
        if (\is_string($tubes) && '' !== $tubes) {
            $list = array_values(array_unique(array_filter(array_map('trim', explode(',', $tubes)))));
            if ([] !== $list) {
                return $list;
            }
        }

        return [PutOptions::DEFAULT_TUBE];
    }

    private function resolveTable(): string
    {
        $table = env(self::ENV_DB_TABLE);
        if (\is_string($table) && '' !== $table) {
            return $table;
        }

        return DbQueue::DEFAULT_TABLE;
    }

    private function resolveQueueLogger(ContainerInterface $container): LoggerInterface
    {
        if ($container->has(LoggerFactoryInterface::class)) {
            /** @var LoggerFactoryInterface $loggerFactory */
            $loggerFactory = $container->get(LoggerFactoryInterface::class);

            return $loggerFactory->create(DbQueue::class);
        }
        if ($container->has(LoggerInterface::class)) {
            /** @var LoggerInterface $logger */
            $logger = $container->get(LoggerInterface::class);

            return $logger;
        }

        return new NullLogger();
    }
}
