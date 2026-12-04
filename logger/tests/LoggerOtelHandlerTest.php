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
    /**
     * 'otel' handler 的实现类（OtelLogHandler）随 kuiper/otel 的 logs 信号
     * 发布；拆包仓独立 CI 在该版本发布前可能装到旧版 kuiper/otel（类不存在，
     * LoggerConfiguration 按「未安装 kuiper/otel」抛 InvalidArgumentException），
     * 此时守卫跳过。monorepo 内 kuiper/otel 与 logger 同仓同版，测试全量执行.
     */
    private function requireOtelLogHandler(): void
    {
        if (!class_exists(LoggerConfiguration::OTEL_HANDLER_CLASS)) {
            self::markTestSkipped(sprintf('已安装的 kuiper/otel 不含 %s（logs 信号未发布），跳过', LoggerConfiguration::OTEL_HANDLER_CLASS));
        }
    }

    public function testOtelHandlerIsNotMountedByDefault(): void
    {
        $configuration = $this->createConfiguration([
            'application' => [
                'logging' => ['loggers' => ['root' => []]],
            ],
        ]);

        $this->assertSame([], $this->createRootHandlers($configuration, $this->loggingConfig()));
    }

    /**
     * 显式声明 ['type' => 'otel'] 等价于自动挂载：同样以
     * application.otel.logs.enabled 为开关（kuiper/otel 只在该开关下
     * 装配 Provider 与 handler Bean）.
     */
    public function testExplicitOtelHandlerTypeIsMounted(): void
    {
        $this->requireOtelLogHandler();
        $loggingConfig = $this->loggingConfig([
            'handlers' => [['type' => 'otel']],
        ]);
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

    /**
     * 显式声明 handler 而不开 logs 开关：两处判定不一致，启动期给出
     * 可读报错（否则容器在解析 OtelLogHandler 时抛裸 InvalidDefinition，
     * TODO #53）.
     */
    public function testExplicitOtelHandlerWithoutLogsEnabledIsRejected(): void
    {
        $this->requireOtelLogHandler();
        $loggingConfig = $this->loggingConfig([
            'handlers' => [['type' => 'otel']],
        ]);
        $configuration = $this->createConfiguration([
            'application' => [
                'logging' => ['loggers' => ['root' => $loggingConfig['loggers']['root']]],
            ],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('显式声明 otel 日志 handler 需要开启 application.otel.logs.enabled');
        $this->createRootHandlers($configuration, $loggingConfig);
    }

    /**
     * application.otel.logs.enabled 打开时自动挂载（配置由 kuiper/otel 写入）.
     */
    public function testOtelHandlerIsMountedWhenLogsEnabled(): void
    {
        $this->requireOtelLogHandler();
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
