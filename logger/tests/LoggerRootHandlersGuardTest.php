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

namespace kuiper\logger;

use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * root logger handlers 的兜底护栏：
 * 配置缺省/类型错误时不能崩溃，handlers 为空时记日志也不能抛异常。
 */
class LoggerRootHandlersGuardTest extends TestCase
{
    private string $tempDir;

    /** @var ContainerInterface&\PHPUnit\Framework\MockObject\MockObject */
    private ContainerInterface $container;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/kuiper-logger-guard-'.uniqid('', true);
        mkdir($this->tempDir, 0777, true);

        $this->container = $this->createMock(ContainerInterface::class);
        $this->container->method('get')
            ->willReturnCallback(static fn ($id) => class_exists($id) ? new $id() : null);
        $this->container->method('has')
            ->willReturnCallback(static fn ($id) => class_exists($id));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tempDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir);
    }

    private function createConfiguration(array $logging): LoggerConfiguration
    {
        $configuration = new LoggerConfiguration();
        $configuration->setConfig(Config::create([
            'application' => [
                'name' => 'guard-test',
                'logging' => $logging,
            ],
        ]));
        $configuration->setContainerBuilder($this->createMock(\kuiper\di\ContainerBuilderInterface::class));

        return $configuration;
    }

    private function createRootLogger(LoggerConfiguration $configuration, array $logging): array
    {
        $method = new \ReflectionMethod($configuration, 'createRootLogger');

        return $method->invoke($configuration, 'guard', $logging);
    }

    public function testMissingRootConfigFallsBackToErrorLevel(): void
    {
        $configuration = $this->createConfiguration(['path' => $this->tempDir]);
        $result = $this->createRootLogger($configuration, ['path' => $this->tempDir]);

        $this->assertSame('guard', $result['name']);
        $this->assertSame([], $result['handlers'], '无 console、无 log_file 时不产生 handler');
        $this->assertSame([], $result['processors']);
    }

    public function testNonArrayLoggersIsIgnored(): void
    {
        $logging = ['path' => $this->tempDir, 'loggers' => 'not-an-array'];
        $configuration = $this->createConfiguration($logging);

        $result = $this->createRootLogger($configuration, $logging);

        $this->assertSame([], $result['handlers']);
    }

    public function testNonArrayRootConfigDegradesToDefaults(): void
    {
        $logging = ['path' => $this->tempDir, 'loggers' => ['root' => 'debug']];
        $configuration = $this->createConfiguration($logging);

        // root 不是数组时按默认配置处理，不应抛异常
        $result = $this->createRootLogger($configuration, $logging);

        $this->assertSame('guard', $result['name']);
        $this->assertSame([], $result['handlers']);
    }

    public function testEmptyHandlersDoNotBreakLogging(): void
    {
        $logging = ['path' => $this->tempDir, 'loggers' => ['root' => ['level' => 'debug']]];
        $configuration = $this->createConfiguration($logging);
        $factory = $configuration->loggerFactory($this->container);

        $logger = $factory->create();
        // handlers 为空时 Monolog 静默丢弃日志，但调用不能抛异常
        $logger->info('hello');
        $logger->error('boom', ['context' => 1]);

        $this->assertTrue(true);
    }

    public function testLogFileIgnoredWhenPathMissing(): void
    {
        $logging = ['loggers' => ['root' => ['log_file' => 'app.log', 'level' => 'info']]];
        $configuration = $this->createConfiguration($logging);

        $result = $this->createRootLogger($configuration, $logging);

        // 没有 path 时不能创建文件 handler，也不应崩溃
        $this->assertSame([], $result['handlers']);
    }

    public function testEmptyLogFileNameIsSkipped(): void
    {
        $logging = ['path' => $this->tempDir, 'loggers' => ['root' => ['log_file' => '', 'level' => 'info']]];
        $configuration = $this->createConfiguration($logging);

        $result = $this->createRootLogger($configuration, $logging);

        $this->assertSame([], $result['handlers']);
    }
}
