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

namespace kuiper\otel\tests;

use Composer\Autoload\ClassLoader;
use kuiper\di\ConfigDefinitionSource;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\logger\LoggerConfiguration;
use kuiper\otel\OtelConfiguration;
use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use kuiper\otel\event\FlushTelemetryOnRequest;
use kuiper\otel\log\OtelLogHandler;
use kuiper\otel\middleware\TraceWebRequest;
use Monolog\Logger;
use OpenTelemetry\SDK\Logs\LoggerProviderInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * 信号开关组合矩阵（TODO #53 回归）.
 *
 * logs 信号独立于总开关：`application.otel.logs.enabled` 单独开启即可导出
 * 日志，不隐含开启 traces/metrics；总开关 `application.otel.enabled` 控制
 * traces/metrics 信号与埋点挂载。四个组合断言容器都可启动，且 signals 与
 * Bean 装配符合组合语义。
 *
 * 容器同时装 LoggerConfiguration 与 OtelConfiguration（与真实应用一致）：
 * #53 的故障形态就是 logger 自动挂载的 'otel' handler 解析不到
 * LoggerProvider Bean，get(LoggerInterface) 抛 InvalidDefinition。
 *
 * OTLP 导出器只构造不发送，测试无需 Collector 服务。
 */
class OtelSignalCombinationTest extends TestCase
{
    private const ENV_NAMES = [
        'OTEL_ENABLED',
        'OTEL_SERVICE_NAME',
        'OTEL_LOGS_ENABLED',
        'OTEL_LOGS_LEVEL',
        'OTEL_TRACES_ENABLED',
        'OTEL_METRICS_ENABLED',
    ];

    /**
     * @var array<string, array{0: mixed, 1: mixed, 2: mixed}>
     */
    private array $envBackup = [];

    private Config $config;

    protected function setUp(): void
    {
        foreach (self::ENV_NAMES as $name) {
            $this->envBackup[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => [$env, $server, $raw]) {
            unset($_ENV[$name], $_SERVER[$name]);
            if (null !== $env) {
                $_ENV[$name] = $env;
            }
            if (null !== $server) {
                $_SERVER[$name] = $server;
            }
            if (false !== $raw) {
                putenv($name.'='.$raw);
            }
        }
        Telemetry::setInstance(null);
    }

    /**
     * 双开：完整可观测性——traces/metrics 采集，logs 导出，otel handler 挂载.
     */
    public function testBothSwitchesOn(): void
    {
        $container = $this->createContainer([
            'OTEL_ENABLED' => 'true',
            'OTEL_SERVICE_NAME' => 'demo',
            'OTEL_LOGS_ENABLED' => 'true',
        ]);

        $this->assertOtelHandlerMounted($container);
        $this->assertInstanceOf(LoggerProviderInterface::class, $container->get(LoggerProviderInterface::class));
        $this->assertInstanceOf(TelemetryMetrics::class, $container->get(TelemetryMetrics::class));
        $this->assertInstanceOf(FlushTelemetryOnRequest::class, $container->get(FlushTelemetryOnRequest::class));

        $telemetry = $container->get(Telemetry::class);
        $this->assertTrue($telemetry->isStarted());
        $this->assertTrue($telemetry->isTracingEnabled());
        $this->assertTrue($telemetry->isMetricsEnabled());
        $this->assertTrue($telemetry->isLogsEnabled());
        $this->assertNotNull($telemetry->getLoggerProvider());

        $this->assertContains(FlushTelemetryOnRequest::class, $this->listeners($this->config));
        $this->assertContains(TraceWebRequest::class, $this->webMiddleware($this->config));
    }

    /**
     * 仅 logs：总开关关闭，logs 信号独立开启——容器可启动，logger 正常
     * （#53 回归：此前 get(LoggerInterface) 抛 InvalidDefinition），
     * traces/metrics 不产生任何流量.
     */
    public function testLogsOnly(): void
    {
        $container = $this->createContainer([
            'OTEL_LOGS_ENABLED' => 'true',
            'OTEL_SERVICE_NAME' => 'demo',
        ]);

        $this->assertOtelHandlerMounted($container);
        $this->assertInstanceOf(LoggerProviderInterface::class, $container->get(LoggerProviderInterface::class));
        $this->assertInstanceOf(FlushTelemetryOnRequest::class, $container->get(FlushTelemetryOnRequest::class));

        $telemetry = $container->get(Telemetry::class);
        $this->assertFalse($telemetry->isStarted());
        $this->assertFalse($telemetry->isTracingEnabled());
        // metrics 信号跟随总开关，不随 logs 开启
        $this->assertFalse($telemetry->isMetricsEnabled());
        $this->assertNull($telemetry->getMetricScheduler());
        $this->assertTrue($telemetry->isLogsEnabled());
        $this->assertNotNull($telemetry->getLoggerProvider());

        // logs-only 挂冲刷监听器，但不挂任何 traces 埋点
        $this->assertContains(FlushTelemetryOnRequest::class, $this->listeners($this->config));
        $this->assertNotContains(TraceWebRequest::class, $this->webMiddleware($this->config));
    }

    /**
     * 仅 traces：总开关开启、metrics/logs 关闭——trace 采集正常，
     * 无 otel handler（get(LoggerInterface) 也不受影响）.
     */
    public function testTracesOnly(): void
    {
        $container = $this->createContainer([
            'OTEL_ENABLED' => 'true',
            'OTEL_SERVICE_NAME' => 'demo',
            'OTEL_METRICS_ENABLED' => 'false',
        ]);

        $this->assertOtelHandlerNotMounted($container);
        $this->expectExceptionIfMissingBean(LoggerProviderInterface::class, $container);
        $this->expectExceptionIfMissingBean(OtelLogHandler::class, $container);

        $telemetry = $container->get(Telemetry::class);
        $this->assertTrue($telemetry->isStarted());
        $this->assertTrue($telemetry->isTracingEnabled());
        $this->assertFalse($telemetry->isMetricsEnabled());
        $this->assertFalse($telemetry->isLogsEnabled());
        $this->assertNull($telemetry->getLoggerProvider());
    }

    /**
     * 全关：OTel 完全关闭，logger 正常工作，不注册任何信号 Bean.
     */
    public function testAllOff(): void
    {
        $container = $this->createContainer([]);

        $this->assertOtelHandlerNotMounted($container);
        $this->expectExceptionIfMissingBean(LoggerProviderInterface::class, $container);
        $this->expectExceptionIfMissingBean(OtelLogHandler::class, $container);

        $telemetry = $container->get(Telemetry::class);
        $this->assertFalse($telemetry->isStarted());
        $this->assertFalse($telemetry->isMetricsEnabled());
        $this->assertNull($telemetry->getMetricScheduler());
        $this->assertFalse($telemetry->isLogsEnabled());
        $this->assertNull($telemetry->getLoggerProvider());

        $this->assertNotContains(FlushTelemetryOnRequest::class, $this->listeners($this->config));
    }

    /**
     * logs-only 缺 service_name：启动期抛可读配置异常（不是裸 InvalidDefinition）.
     */
    public function testLogsOnlyRequiresServiceName(): void
    {
        $this->expectException(\kuiper\otel\OtelException::class);
        $this->expectExceptionMessage('启用 OTel logs');

        $this->createContainer([
            'OTEL_LOGS_ENABLED' => 'true',
        ]);
    }

    private function assertOtelHandlerMounted(ContainerInterface $container): void
    {
        $handlers = $this->loggerHandlers($container);
        $this->assertContains(OtelLogHandler::class, $handlers);
        $this->assertInstanceOf(OtelLogHandler::class, $container->get(OtelLogHandler::class));
    }

    private function assertOtelHandlerNotMounted(ContainerInterface $container): void
    {
        $this->assertNotContains(OtelLogHandler::class, $this->loggerHandlers($container));
    }

    /**
     * @return list<string>
     */
    private function loggerHandlers(ContainerInterface $container): array
    {
        $logger = $container->get(LoggerInterface::class);
        $this->assertInstanceOf(Logger::class, $logger);
        /** @var list<object> $monologHandlers */
        $monologHandlers = $logger->getHandlers();
        $classes = [];
        foreach ($monologHandlers as $handler) {
            $classes[] = get_class($handler);
        }

        return $classes;
    }

    private function expectExceptionIfMissingBean(string $id, ContainerInterface $container): void
    {
        try {
            $container->get($id);
            $this->fail(sprintf('Bean %s 不应注册（PHP-DI 对接口会因无法实例化而抛 InvalidDefinition）', $id));
        } catch (\DI\Definition\Exception\InvalidDefinition) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @return list<string>
     */
    private function listeners(Config $config): array
    {
        /** @var mixed $listeners */
        $listeners = $config->get('application.listeners', []);

        return is_array($listeners) ? array_values(array_filter($listeners, 'is_string')) : [];
    }

    /**
     * @return list<string>
     */
    private function webMiddleware(Config $config): array
    {
        /** @var mixed $middleware */
        $middleware = $config->get('application.web.middleware', []);

        return is_array($middleware) ? array_values(array_filter($middleware, 'is_string')) : [];
    }

    /**
     * @param array<string, string> $env
     */
    private function createContainer(array $env = []): ContainerInterface
    {
        foreach ($env as $name => $value) {
            $_ENV[$name] = $value;
        }

        $this->config = Config::create([]);
        $config = $this->config;
        $builder = new ContainerBuilder(new ClassLoader(), $config);
        $builder->addDefinitions(new ConfigDefinitionSource($config));
        $builder->addConfiguration(new LoggerConfiguration());
        $builder->addConfiguration(new OtelConfiguration());

        return $builder->build();
    }
}
