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
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * root logger 的 'otel' handler 类型.
 *
 * handler 实现位于 kuiper/otel 包，logger 包只按类名装配（容器实例化），
 * 依赖方向见 LoggerConfiguration::OTEL_HANDLER_CLASS。
 */
class LoggerOtelHandlerTest extends TestCase
{
    public function testOtelHandlerIsNotMountedByDefault(): void
    {
        $configuration = $this->createConfiguration([
            'application' => [
                'logging' => ['loggers' => ['root' => []]],
            ],
        ]);

        $this->assertSame([], $this->createRootHandlers($configuration, $this->loggingConfig()));
    }

    public function testExplicitOtelHandlerTypeIsMounted(): void
    {
        $loggingConfig = $this->loggingConfig([
            'handlers' => [['type' => 'otel']],
        ]);
        $configuration = $this->createConfiguration([
            'application' => [
                'logging' => ['loggers' => ['root' => $loggingConfig['loggers']['root']]],
            ],
        ]);

        $this->assertSame(
            [['handler' => LoggerConfiguration::OTEL_HANDLER_CLASS]],
            $this->createRootHandlers($configuration, $loggingConfig)
        );
    }

    /**
     * application.otel.logs.enabled 打开时自动挂载（配置由 kuiper/otel 写入）.
     */
    public function testOtelHandlerIsMountedWhenLogsEnabled(): void
    {
        $loggingConfig = $this->loggingConfig();
        $configuration = $this->createConfiguration([
            'application' => [
                'otel' => ['logs' => ['enabled' => true]],
                'logging' => ['loggers' => ['root' => $loggingConfig['loggers']['root']]],
            ],
        ]);

        $this->assertSame(
            [['handler' => LoggerConfiguration::OTEL_HANDLER_CLASS]],
            $this->createRootHandlers($configuration, $loggingConfig)
        );
    }

    public function testOtelHandlerIsNotMountedWhenLogsDisabled(): void
    {
        $loggingConfig = $this->loggingConfig();
        $configuration = $this->createConfiguration([
            'application' => [
                'otel' => ['logs' => ['enabled' => false]],
                'logging' => ['loggers' => ['root' => $loggingConfig['loggers']['root']]],
            ],
        ]);

        $this->assertSame([], $this->createRootHandlers($configuration, $loggingConfig));
    }

    public function testUnknownHandlerTypeIsRejected(): void
    {
        $loggingConfig = $this->loggingConfig([
            'handlers' => [['type' => 'kafka']],
        ]);
        $configuration = $this->createConfiguration([
            'application' => [
                'logging' => ['loggers' => ['root' => $loggingConfig['loggers']['root']]],
            ],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('不支持的日志 handler 类型: kafka');
        $this->createRootHandlers($configuration, $loggingConfig);
    }

    /**
     * handler 定义是类名字符串，由 LoggerFactory 交给容器实例化.
     */
    public function testHandlerClassIsResolvedFromTheContainer(): void
    {
        /** @var list<string> $resolved */
        $resolved = [];
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(function (string $id) use (&$resolved): StreamHandler {
            $resolved[] = $id;

            return new StreamHandler('php://memory', Level::Debug);
        });

        $factory = new LoggerFactory($container, [
            'loggers' => [
                'root' => [
                    'name' => 'root',
                    'handlers' => [['handler' => LoggerConfiguration::OTEL_HANDLER_CLASS]],
                ],
            ],
        ]);
        $factory->create();

        $this->assertContains(LoggerConfiguration::OTEL_HANDLER_CLASS, $resolved);
    }

    /**
     * @param array<mixed> $config
     */
    private function createConfiguration(array $config): LoggerConfiguration
    {
        $configuration = new LoggerConfiguration();
        $configuration->setConfig(Config::create($config));

        return $configuration;
    }

    /**
     * @param array<mixed> $rootConfig
     *
     * @return array<string, mixed>
     */
    private function loggingConfig(array $rootConfig = []): array
    {
        return [
            'loggers' => [
                'root' => array_replace(['name' => 'root'], $rootConfig),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $loggingConfig
     *
     * @return array<mixed>
     */
    private function createRootHandlers(LoggerConfiguration $configuration, array $loggingConfig): array
    {
        $method = new \ReflectionMethod($configuration, 'createRootLogger');
        $method->setAccessible(true);
        /** @var array<string, mixed> $root */
        $root = $method->invoke($configuration, 'test-app', $loggingConfig);

        /** @var array<mixed> $handlers */
        $handlers = $root['handlers'];

        return $handlers;
    }
}
