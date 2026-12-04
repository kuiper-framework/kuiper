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
use kuiper\otel\OtelConfiguration;
use kuiper\otel\OtelException;
use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryOptions;
use kuiper\otel\log\OtelLogHandler;
use Monolog\Level;
use OpenTelemetry\SDK\Logs\LoggerProviderInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * logs 信号的配置合并与 Bean 装配.
 *
 * OTLP 导出器只构造不发送，测试无需 Collector 服务。
 */
class OtelLogsConfigurationTest extends TestCase
{
    private const ENV_NAMES = [
        'OTEL_ENABLED',
        'OTEL_SERVICE_NAME',
        'OTEL_LOGS_ENABLED',
        'OTEL_LOGS_LEVEL',
    ];

    /**
     * @var array<string, array{0: mixed, 1: mixed, 2: mixed}>
     */
    private array $envBackup = [];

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

    public function testLogsAreDisabledByDefault(): void
    {
        $config = $this->applyConfiguration();

        $this->assertFalse($config->get('application.otel.logs.enabled'));
        $this->assertSame('warning', $config->get('application.otel.logs.level'));
    }

    public function testLogsConfigurationIsReadFromEnvironment(): void
    {
        $_ENV['OTEL_SERVICE_NAME'] = 'demo';
        $_ENV['OTEL_LOGS_ENABLED'] = 'true';
        $_ENV['OTEL_LOGS_LEVEL'] = 'error';

        $config = $this->applyConfiguration();

        $this->assertTrue($config->get('application.otel.logs.enabled'));
        $this->assertSame('error', $config->get('application.otel.logs.level'));
    }

    /**
     * logs 启用时：LoggerProvider 与 OtelLogHandler 两个 Bean 都装配，
     * 且 handler 的级别来自配置.
     */
    public function testLogsBeansAreWiredWhenEnabled(): void
    {
        $container = $this->createContainer([
            'OTEL_ENABLED' => 'true',
            'OTEL_SERVICE_NAME' => 'demo',
            'OTEL_LOGS_ENABLED' => 'true',
            'OTEL_LOGS_LEVEL' => 'error',
        ]);

        $this->assertInstanceOf(LoggerProviderInterface::class, $container->get(LoggerProviderInterface::class));

        $handler = $container->get(OtelLogHandler::class);
        $this->assertInstanceOf(OtelLogHandler::class, $handler);
        $this->assertSame(Level::Error, $handler->getLevel());

        $telemetry = $container->get(Telemetry::class);
        $this->assertTrue($telemetry->isLogsEnabled());
        $this->assertNotNull($telemetry->getLoggerProvider());
    }

    /**
     * logs 未启用时：不注册 OtelLogHandler（容器取不到）.
     */
    public function testOtelLogHandlerIsNotRegisteredWhenLogsDisabled(): void
    {
        $container = $this->createContainer([
            'OTEL_ENABLED' => 'true',
            'OTEL_SERVICE_NAME' => 'demo',
        ]);

        // Bean 未注册时 PHP-DI 会尝试自动装配，因接口无法实例化而失败
        $this->expectException(\DI\Definition\Exception\InvalidDefinition::class);
        $container->get(OtelLogHandler::class);
    }

    /**
     * logs 信号独立于总开关（TODO #53）：只开 logs.enabled 时 Provider 与
     * OtelLogHandler 两个 Bean 也要装配，容器可正常解析 logger.
     */
    public function testLogsBeansAreWiredWithoutMasterSwitch(): void
    {
        $container = $this->createContainer([
            'OTEL_SERVICE_NAME' => 'demo',
            'OTEL_LOGS_ENABLED' => 'true',
        ]);

        $this->assertInstanceOf(LoggerProviderInterface::class, $container->get(LoggerProviderInterface::class));
        $this->assertInstanceOf(OtelLogHandler::class, $container->get(OtelLogHandler::class));

        $telemetry = $container->get(Telemetry::class);
        $this->assertFalse($telemetry->isStarted());
        $this->assertFalse($telemetry->isTracingEnabled());
        $this->assertTrue($telemetry->isLogsEnabled());
        $this->assertNotNull($telemetry->getLoggerProvider());
    }

    /**
     * 非法日志级别直接抛配置异常，不静默落回默认.
     */
    public function testInvalidLogsLevelIsRejected(): void
    {
        $this->expectException(OtelException::class);
        $this->expectExceptionMessage('Invalid log level "verbose"');

        TelemetryOptions::fromConfig(['enabled' => false, 'logs' => ['level' => 'verbose']]);
    }

    private function applyConfiguration(?Config $config = null): Config
    {
        $config ??= Config::create();
        $configuration = new OtelConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        return $config;
    }

    /**
     * @param array<string, string> $env
     */
    private function createContainer(array $env = []): ContainerInterface
    {
        foreach ($env as $name => $value) {
            $_ENV[$name] = $value;
        }

        $config = Config::create([]);
        $builder = new ContainerBuilder(new ClassLoader(), $config);
        $builder->addDefinitions(new ConfigDefinitionSource($config));
        $builder->addConfiguration(new OtelConfiguration());

        return $builder->build();
    }
}
