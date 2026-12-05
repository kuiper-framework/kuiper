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

use PHPUnit\Framework\TestCase;

class TaskDriversTest extends TestCase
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

    public function testDefaultsToFileWhenServerModeIsPhp(): void
    {
        self::assertSame(TaskDrivers::DRIVER_FILE, TaskDrivers::resolve());
    }

    public function testDefaultsToFileWhenServerModeIsFrankenphp(): void
    {
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'frankenphp';

        self::assertSame(TaskDrivers::DRIVER_FILE, TaskDrivers::resolve());
    }

    public function testDefaultsToFileWhenSwooleWithoutTaskWorker(): void
    {
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
        $_ENV[TaskDrivers::ENV_TASK_WORKER_NUM] = '0';

        self::assertSame(TaskDrivers::DRIVER_FILE, TaskDrivers::resolve());
    }

    public function testDefaultsToFileWhenSwooleTaskWorkerUnset(): void
    {
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';

        self::assertSame(TaskDrivers::DRIVER_FILE, TaskDrivers::resolve());
    }

    public function testResolvesSwooleWhenTaskWorkerEnabled(): void
    {
        // 一期默认路径回归：swoole 模式 + task worker 已启用
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
        $_ENV[TaskDrivers::ENV_TASK_WORKER_NUM] = '2';

        self::assertSame(TaskDrivers::DRIVER_SWOOLE, TaskDrivers::resolve());
    }

    public function testExplicitFileDriverOverridesSwooleTaskWorker(): void
    {
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
        $_ENV[TaskDrivers::ENV_TASK_WORKER_NUM] = '2';
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_FILE;

        self::assertSame(TaskDrivers::DRIVER_FILE, TaskDrivers::resolve());
    }

    public function testExplicitSwooleDriverRequiresSwooleServerMode(): void
    {
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_SWOOLE;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires SERVER_MODE=swoole');
        TaskDrivers::resolve();
    }

    public function testExplicitSwooleDriverAcceptedInSwooleMode(): void
    {
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_SWOOLE;

        self::assertSame(TaskDrivers::DRIVER_SWOOLE, TaskDrivers::resolve());
    }

    public function testExplicitBeanstalkdDriverNeedsNoServerMode(): void
    {
        // beanstalkd 是独立中间件服务：php 模式直接可用（与 swoole 不同）
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_BEANSTALKD;

        self::assertSame(TaskDrivers::DRIVER_BEANSTALKD, TaskDrivers::resolve());
    }

    public function testExplicitBeanstalkdDriverAcceptedInSwooleMode(): void
    {
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
        $_ENV[TaskDrivers::ENV_TASK_WORKER_NUM] = '2';
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_BEANSTALKD;

        self::assertSame(TaskDrivers::DRIVER_BEANSTALKD, TaskDrivers::resolve());
    }

    public function testExplicitDbDriverNeedsNoServerMode(): void
    {
        // db 驱动落应用自有数据库：php 模式直接可用（与 beanstalkd 同类）
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_DB;

        self::assertSame(TaskDrivers::DRIVER_DB, TaskDrivers::resolve());
    }

    public function testExplicitDbDriverAcceptedInSwooleMode(): void
    {
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
        $_ENV[TaskDrivers::ENV_TASK_WORKER_NUM] = '2';
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_DB;

        self::assertSame(TaskDrivers::DRIVER_DB, TaskDrivers::resolve());
    }

    public function testExplicitRedisDriverNeedsNoServerMode(): void
    {
        // redis 是独立存储服务：php 模式直接可用（与 beanstalkd / db 同类）
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_REDIS;

        self::assertSame(TaskDrivers::DRIVER_REDIS, TaskDrivers::resolve());
    }

    public function testExplicitRedisDriverAcceptedInSwooleMode(): void
    {
        $_ENV[TaskDrivers::ENV_SERVER_MODE] = 'swoole';
        $_ENV[TaskDrivers::ENV_TASK_WORKER_NUM] = '2';
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = TaskDrivers::DRIVER_REDIS;

        self::assertSame(TaskDrivers::DRIVER_REDIS, TaskDrivers::resolve());
    }

    public function testRejectsInvalidDriverName(): void
    {
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = 'xyz';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid TASK_DRIVER "xyz"');
        TaskDrivers::resolve();
    }

    public function testInvalidDriverErrorMessageListsAllFiveDrivers(): void
    {
        $_ENV[TaskDrivers::ENV_TASK_DRIVER] = 'xyz';

        try {
            TaskDrivers::resolve();
            self::fail('expect InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            foreach ([TaskDrivers::DRIVER_FILE, TaskDrivers::DRIVER_SWOOLE, TaskDrivers::DRIVER_BEANSTALKD, TaskDrivers::DRIVER_DB, TaskDrivers::DRIVER_REDIS] as $driver) {
                self::assertStringContainsString('"'.$driver.'"', $e->getMessage(), '错误信息列出全部合法驱动（含 redis）');
            }
        }
    }
}
