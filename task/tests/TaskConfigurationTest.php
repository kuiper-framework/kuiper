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

use DI\Definition\Reference;
use kuiper\di\Component;
use kuiper\di\ComponentCollection;
use kuiper\helper\Config;
use kuiper\reflection\analysis\ClassMetadata;
use kuiper\runtime\SwooleServerExtension;
use kuiper\task\attribute\TaskProcessor;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\fixture\MarkedTask;
use kuiper\task\fixture\StubSwooleServer;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use kuiper\task\swoole\Queue;
use kuiper\task\swoole\SwooleServerRegistry;

class TaskConfigurationTest extends TestCase
{
    private const ENV_KEYS = [
        TaskConfiguration::ENV_TASK_WORKER_NUM,
        TaskDrivers::ENV_TASK_DRIVER,
        TaskDrivers::ENV_SERVER_MODE,
    ];

    /**
     * @var array<string, mixed>
     */
    private array $envBackup = [];

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? $_SERVER[$key] ?? null;
            unset($_ENV[$key], $_SERVER[$key]);
        }
        ComponentCollection::clear();
        SwooleServerRegistry::reset();
    }

    protected function tearDown(): void
    {
        foreach (self::ENV_KEYS as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
            $backup = $this->envBackup[$key] ?? null;
            if (null !== $backup) {
                $_ENV[$key] = $backup;
            }
        }
        $this->envBackup = [];
        ComponentCollection::clear();
        SwooleServerRegistry::reset();
    }

    /**
     * 向后兼容红线：SWOOLE_TASK_WORKER_NUM 未设置（默认 0）时不注册任何定义，
     * 容器行为与未安装本组件完全一致.
     */
    public function testDefinitionsEmptyByDefault(): void
    {
        self::assertSame([], $this->createConfiguration()->getDefinitions());
    }

    public function testDefinitionsEmptyWhenTaskWorkerNumIsZero(): void
    {
        $_ENV[TaskConfiguration::ENV_TASK_WORKER_NUM] = '0';

        self::assertSame([], $this->createConfiguration()->getDefinitions());
    }

    public function testDefinitionsWhenEnabled(): void
    {
        $this->setSwooleMode();
        $_ENV[TaskConfiguration::ENV_TASK_WORKER_NUM] = '1';
        $config = Config::create();
        $configuration = new TaskConfiguration();
        $configuration->setConfig($config);

        $definitions = $configuration->getDefinitions();

        self::assertSame(
            [QueueInterface::class, DispatcherInterface::class, SwooleServerExtension::class],
            array_keys($definitions),
        );
        // DispatcherInterface 与 QueueInterface 是同一个实例（alias）
        self::assertInstanceOf(Reference::class, $definitions[DispatcherInterface::class]);
        self::assertSame(QueueInterface::class, $definitions[DispatcherInterface::class]->getTargetEntryName());
        // TaskEventListener 挂进 application.listeners
        self::assertContains(TaskEventListener::class, $config->get('application.listeners'));
    }

    /**
     * 二期驱动选择：显式 TASK_DRIVER=file 时 swoole 驱动让位（零定义，
     * 文件驱动由 FileTaskConfiguration 装配）.
     */
    public function testDefinitionsEmptyWhenExplicitFileDriver(): void
    {
        $this->setSwooleMode();
        $_ENV[TaskConfiguration::ENV_TASK_WORKER_NUM] = '1';
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_FILE;

        self::assertSame([], $this->createConfiguration()->getDefinitions());
    }

    /**
     * 驱动解析为 file（如 php 模式）时 swoole 驱动不装配.
     */
    public function testDefinitionsEmptyWhenDriverIsFile(): void
    {
        $_ENV[TaskConfiguration::ENV_TASK_WORKER_NUM] = '1';

        self::assertSame([], $this->createConfiguration()->getDefinitions());
    }

    public function testListenerRegisteredOnceWhenRepeatedlyResolved(): void
    {
        $this->setSwooleMode();
        $_ENV[TaskConfiguration::ENV_TASK_WORKER_NUM] = '1';
        $config = Config::create();

        foreach ([1, 2] as $i) {
            $configuration = new TaskConfiguration();
            $configuration->setConfig($config);
            $configuration->getDefinitions();
        }

        $listeners = $config->get('application.listeners');
        self::assertCount(1, array_filter($listeners, static fn ($l) => TaskEventListener::class === $l), '重复解析不重复注册');
    }

    /**
     * @requires extension swoole
     */
    public function testCreateQueueRegistersProcessorsFromAttributeScan(): void
    {
        $this->setSwooleMode();
        $_ENV[TaskConfiguration::ENV_TASK_WORKER_NUM] = '1';
        // 模拟组件扫描结果：#[TaskProcessor] 是纯元数据组件，标注类不进容器
        ComponentCollection::register(new Component(
            new TaskProcessor(FooTaskProcessor::class),
            $this->createClassMetadata(MarkedTask::class),
        ));

        $processor = new FooTaskProcessor();
        SwooleServerRegistry::setServer(StubSwooleServer::shared());
        $queue = $this->createEnabledConfiguration()->createQueue(
            $this->createContainer([FooTaskProcessor::class => $processor])
        );

        self::assertInstanceOf(Queue::class, $queue);
        // 分发表已注册：不再需要容器解析（直接命中注册表）
        self::assertInstanceOf(FooTaskProcessor::class, $queue->getProcessor(new MarkedTask(1)));
    }

    public function testCreateQueueRequiresRegisteredServer(): void
    {
        $configuration = $this->createEnabledConfiguration();

        $this->expectException(\LogicException::class);
        $configuration->createQueue($this->createContainer([]));
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleServerRegistryRoundtrip(): void
    {
        self::assertFalse(SwooleServerRegistry::hasServer());

        $server = StubSwooleServer::shared();
        SwooleServerRegistry::setServer($server);

        self::assertTrue(SwooleServerRegistry::hasServer());
        self::assertSame($server, SwooleServerRegistry::getServer());

        SwooleServerRegistry::reset();
        self::assertFalse(SwooleServerRegistry::hasServer());
        $this->expectException(\LogicException::class);
        SwooleServerRegistry::getServer();
    }

    private function createConfiguration(): TaskConfiguration
    {
        return new TaskConfiguration();
    }

    private function setSwooleMode(): void
    {
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
    }

    private function createEnabledConfiguration(): TaskConfiguration
    {
        $configuration = new TaskConfiguration();
        $configuration->setConfig(Config::create());

        return $configuration;
    }

    private function createClassMetadata(string $className): ClassMetadata
    {
        $reflection = new \ReflectionClass($className);

        $fileName = $reflection->getFileName();
        if (false === $fileName) {
            $fileName = 'unknown';
        }

        $parentClass = $reflection->getParentClass();
        $parentClassName = false === $parentClass ? null : $parentClass->getName();

        return new ClassMetadata(
            $reflection->getName(),
            $reflection->getNamespaceName(),
            $fileName,
            $reflection->isInterface() ? 'interface' : ($reflection->isTrait() ? 'trait' : 'class'),
            $parentClassName,
            $reflection->getInterfaceNames(),
            $reflection->getTraitNames(),
            $reflection->isAbstract(),
            $reflection->isFinal(),
            method_exists($reflection, 'isReadOnly') ? $reflection->isReadOnly() : false
        );
    }

    /**
     * @param array<string, mixed> $entries
     */
    private function createContainer(array $entries): ContainerInterface
    {
        return new class($entries) implements ContainerInterface {
            /**
             * @param array<string, mixed> $entries
             */
            public function __construct(private readonly array $entries)
            {
            }

            public function get(string $id): mixed
            {
                return $this->entries[$id];
            }

            public function has(string $id): bool
            {
                return \array_key_exists($id, $this->entries);
            }
        };
    }
}
