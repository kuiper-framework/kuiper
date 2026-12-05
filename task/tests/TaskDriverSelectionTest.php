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

use kuiper\di\DefinitionConfiguration;
use kuiper\helper\Config;
use kuiper\helper\ConfigAwareInterface;
use kuiper\runtime\SwooleServerExtension;
use kuiper\task\command\TaskCleanupCommand;
use PHPUnit\Framework\TestCase;
use kuiper\task\beanstalk\BeanstalkTaskConfiguration;
use kuiper\task\db\DbTaskConfiguration;
use kuiper\task\file\FileTaskConfiguration;
use kuiper\task\redis\RedisTaskConfiguration;

/**
 * 驱动选择装配矩阵：TaskConfiguration（swoole）与 FileTaskConfiguration（file）
 * 按同一 {@see TaskDrivers::resolve()} 互补接管，任何组合下 QueueInterface
 * 恰好由一个驱动注册.
 */
class TaskDriverSelectionTest extends TestCase
{
    private const ENV_KEYS = [
        TaskDrivers::ENV_TASK_DRIVER,
        TaskDrivers::ENV_SERVER_MODE,
        TaskDrivers::ENV_TASK_WORKER_NUM,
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
    }

    /**
     * php 模式（默认）：文件驱动装配.
     */
    public function testPhpModeAssemblesFileDriver(): void
    {
        $this->assertFileDriverWins(function (): void {
        });
    }

    /**
     * frankenphp 模式：文件驱动装配.
     */
    public function testFrankenphpModeAssemblesFileDriver(): void
    {
        $this->assertFileDriverWins(function (): void {
            $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'frankenphp';
        });
    }

    /**
     * swoole 模式 + task worker 未启用：文件驱动兜底.
     */
    public function testSwooleWithoutTaskWorkerAssemblesFileDriver(): void
    {
        $this->assertFileDriverWins(function (): void {
            $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
        });
    }

    /**
     * swoole 模式 + task worker 已启用：一期 swoole 驱动接管（回归红线）.
     */
    public function testSwooleWithTaskWorkerAssemblesSwooleDriver(): void
    {
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
        $_ENV[TaskDrivers::ENV_TASK_WORKER_NUM] = '1';

        self::assertSame(
            [QueueInterface::class, DispatcherInterface::class, SwooleServerExtension::class],
            array_keys($this->swooleDefinitions()),
            'swoole 驱动注册三定义',
        );
        self::assertSame([], $this->fileDefinitions(), '文件驱动零定义让位');
    }

    /**
     * 显式 TASK_DRIVER=file 在 swoole 模式下覆盖 swoole 驱动.
     */
    public function testExplicitFileDriverOverridesSwooleTaskWorker(): void
    {
        $this->assertFileDriverWins(function (): void {
            $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
            $_ENV[TaskDrivers::ENV_TASK_WORKER_NUM] = '1';
            $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_FILE;
        });
    }

    /**
     * 显式 TASK_DRIVER=swoole 在 swoole 模式下由 swoole 驱动接管.
     */
    public function testExplicitSwooleDriverInSwooleMode(): void
    {
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
        $_ENV[TaskDrivers::ENV_TASK_WORKER_NUM] = '1';
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_SWOOLE;

        self::assertNotSame([], $this->swooleDefinitions());
        self::assertSame([], $this->fileDefinitions());
    }

    /**
     * 显式 TASK_DRIVER=swoole 但 SERVER_MODE 不是 swoole：装配期失败.
     */
    public function testExplicitSwooleDriverOutsideSwooleModeFailsFast(): void
    {
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_SWOOLE;

        $this->expectException(\InvalidArgumentException::class);
        $this->fileDefinitions();
    }

    /**
     * 显式 TASK_DRIVER=beanstalkd：beanstalkd 驱动接管，其余两驱动零定义
     * （php 模式即可，beanstalkd 是独立中间件与 SERVER_MODE 无关）.
     */
    public function testExplicitBeanstalkdDriverAssemblesBeanstalkDriver(): void
    {
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_BEANSTALKD;

        $definitions = $this->beanstalkDefinitions();
        self::assertSame(
            [QueueInterface::class, DispatcherInterface::class, ConsumerInterface::class, QueueStatInterface::class],
            array_keys($definitions),
            'beanstalkd 驱动注册四定义（含 stat 缝）',
        );
        self::assertSame([], $this->fileDefinitions(), '文件驱动零定义让位');
        self::assertSame([], $this->swooleDefinitions(), 'swoole 驱动零定义让位');
    }

    /**
     * TASK_DRIVER=beanstalkd 且 swoole 模式启用 task worker：显式选择优先，
     * swoole 驱动让位（与 TASK_DRIVER=file 同语义）.
     */
    public function testExplicitBeanstalkdDriverOverridesSwooleTaskWorker(): void
    {
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
        $_ENV[TaskDrivers::ENV_TASK_WORKER_NUM] = '1';
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_BEANSTALKD;

        self::assertNotSame([], $this->beanstalkDefinitions());
        self::assertSame([], $this->swooleDefinitions());
    }

    /**
     * 未显式选驱动时（默认 file），beanstalkd 配置类零定义——
     * 不装 pda/pheanstalk 也无副作用（0.9「依赖缺失不装配」哲学）.
     */
    public function testBeanstalkConfigurationIsIdleWhenFileDriverWins(): void
    {
        self::assertSame([], $this->beanstalkDefinitions());
    }

    /**
     * 显式 TASK_DRIVER=db：db 驱动接管，其余三驱动零定义（php 模式即可，
     * db 驱动落应用自有数据库与 SERVER_MODE 无关）.
     */
    public function testExplicitDbDriverAssemblesDbDriver(): void
    {
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_DB;

        $definitions = $this->dbDefinitions();
        self::assertSame(
            [QueueInterface::class, DispatcherInterface::class, ConsumerInterface::class, QueueStatInterface::class],
            array_keys($definitions),
            'db 驱动注册四定义（含 stat 缝）',
        );
        self::assertSame([], $this->fileDefinitions(), '文件驱动零定义让位');
        self::assertSame([], $this->swooleDefinitions(), 'swoole 驱动零定义让位');
        self::assertSame([], $this->beanstalkDefinitions(), 'beanstalkd 驱动零定义让位');
    }

    /**
     * TASK_DRIVER=db 且 swoole 模式启用 task worker：显式选择优先，
     * swoole 驱动让位（与 beanstalkd / file 同语义）.
     */
    public function testExplicitDbDriverOverridesSwooleTaskWorker(): void
    {
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
        $_ENV[TaskDrivers::ENV_TASK_WORKER_NUM] = '1';
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_DB;

        self::assertNotSame([], $this->dbDefinitions());
        self::assertSame([], $this->swooleDefinitions());
    }

    /**
     * 未显式选驱动时（默认 file），db 配置类零定义——不装 kuiper/db
     * 也无副作用（0.9「依赖缺失不装配」哲学）.
     */
    public function testDbConfigurationIsIdleWhenFileDriverWins(): void
    {
        self::assertSame([], $this->dbDefinitions());
    }

    /**
     * 显式 TASK_DRIVER=redis：redis 驱动接管，其余四驱动零定义（php 模式即可，
     * redis 驱动落独立 redis 实例与 SERVER_MODE 无关）.
     */
    public function testExplicitRedisDriverAssemblesRedisDriver(): void
    {
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_REDIS;

        $definitions = $this->redisDefinitions();
        self::assertSame(
            [QueueInterface::class, DispatcherInterface::class, ConsumerInterface::class, QueueStatInterface::class],
            array_keys($definitions),
            'redis 驱动注册四定义（含 stat 缝）',
        );
        self::assertSame([], $this->fileDefinitions(), '文件驱动零定义让位');
        self::assertSame([], $this->swooleDefinitions(), 'swoole 驱动零定义让位');
        self::assertSame([], $this->beanstalkDefinitions(), 'beanstalkd 驱动零定义让位');
        self::assertSame([], $this->dbDefinitions(), 'db 驱动零定义让位');
    }

    /**
     * TASK_DRIVER=redis 且 swoole 模式启用 task worker：显式选择优先，
     * swoole 驱动让位（与 beanstalkd / db / file 同语义）.
     */
    public function testExplicitRedisDriverOverridesSwooleTaskWorker(): void
    {
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
        $_ENV[TaskDrivers::ENV_TASK_WORKER_NUM] = '1';
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_REDIS;

        self::assertNotSame([], $this->redisDefinitions());
        self::assertSame([], $this->swooleDefinitions());
    }

    /**
     * 未显式选驱动时（默认 file），redis 配置类零定义——不装 ext-redis /
     * predis 也无副作用（0.9「依赖缺失不装配」哲学）.
     */
    public function testRedisConfigurationIsIdleWhenFileDriverWins(): void
    {
        self::assertSame([], $this->redisDefinitions());
    }

    /**
     * redis 驱动不注册 task-cleanup 命令（清理命令是 db 驱动的运维入口；
     * redis 的 buried 保留期清理走驱动方法 + 运维脚本）.
     */
    public function testRedisDriverRegistersNoCleanupCommand(): void
    {
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_REDIS;

        $config = Config::create();
        $configuration = new RedisTaskConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        self::assertSame([], (array) $config->get('application.commands', []), 'redis 驱动不注册任何命令');
    }

    /**
     * db 驱动装配期把 task-cleanup 命令注册进 application.commands
     * （buried 保留策略的运维入口，非 db 驱动下不注册）.
     */
    public function testDbDriverRegistersCleanupCommand(): void
    {
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_DB;

        $config = Config::create();
        $configuration = new DbTaskConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        self::assertSame(
            TaskCleanupCommand::class,
            $config->get('application.commands.'.DbTaskConfiguration::CLEANUP_COMMAND),
            'task-cleanup 命令经 application.commands 注册',
        );
    }

    public function testFileDriverRegistersDispatcherAndConsumerAliases(): void
    {
        $definitions = $this->fileDefinitions();

        self::assertSame(
            [QueueInterface::class, DispatcherInterface::class, ConsumerInterface::class],
            array_keys($definitions),
        );
    }

    private function assertFileDriverWins(callable $setup): void
    {
        $setup();
        self::assertNotSame([], $this->fileDefinitions(), '文件驱动装配');
        self::assertSame([], $this->swooleDefinitions(), 'swoole 驱动零定义让位');
    }

    /**
     * @return array<string, mixed>
     */
    private function swooleDefinitions(): array
    {
        return $this->createConfiguration(TaskConfiguration::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function fileDefinitions(): array
    {
        return $this->createConfiguration(FileTaskConfiguration::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function beanstalkDefinitions(): array
    {
        return $this->createConfiguration(BeanstalkTaskConfiguration::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function dbDefinitions(): array
    {
        return $this->createConfiguration(DbTaskConfiguration::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function redisDefinitions(): array
    {
        return $this->createConfiguration(RedisTaskConfiguration::class);
    }

    /**
     * @param class-string<DefinitionConfiguration> $configurationClass
     *
     * @return array<string, mixed>
     */
    private function createConfiguration(string $configurationClass): array
    {
        $configuration = new $configurationClass();
        if ($configuration instanceof ConfigAwareInterface) {
            $configuration->setConfig(Config::create());
        }

        return $configuration->getDefinitions();
    }
}
