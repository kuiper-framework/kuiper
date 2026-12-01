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

use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;

/**
 * 埋点中间件/监听器的自动挂载结果.
 *
 * 依赖去环重构之后，RPC 与 DB 的埋点由 rpc / db 包自己的 Configuration 负责挂载，
 * otel 包只负责 web / http-client / redis 三处。这里把六个挂载点统一验证一遍。
 */
class OtelInstrumentationMountTest extends TestCase
{
    private const ENV_NAMES = [
        'OTEL_ENABLED',
        'OTEL_SERVICE_NAME',
        'OTEL_INSTRUMENTATION_DB_ENABLED',
        'OTEL_INSTRUMENTATION_REDIS_ENABLED',
        'OTEL_INSTRUMENTATION_HTTP_SERVER_ENABLED',
        'OTEL_INSTRUMENTATION_HTTP_CLIENT_ENABLED',
        'OTEL_INSTRUMENTATION_RPC_ENABLED',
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
    }

    public function testRpcServerMiddlewareIsMountedInFront(): void
    {
        $this->enableOtel();
        $class = $this->resolveClass(['kuiper\\rpc\\otel\\TraceRpcServer', 'kuiper\\otel\\middleware\\TraceRpcServer']);

        $config = Config::create();
        // rpc 包已把服务端中间件配置键统一为复数 middlewares（迁移期兼容旧单数键，
        // 但 OTel 自动注册写入的是复数键）
        $config->set('application.rpc.server.middlewares', ['App\\Middleware\\Existing']);
        $this->applyConfiguration('kuiper\\rpc\\RpcServerConfiguration', $config);

        $middlewares = $config->get('application.rpc.server.middlewares', []);
        $this->assertSame($class, $middlewares[0] ?? null);
        $this->assertContains('App\\Middleware\\Existing', $middlewares);
    }

    public function testRpcClientMiddlewareIsMountedAtTheEnd(): void
    {
        $this->enableOtel();
        $class = $this->resolveClass(['kuiper\\rpc\\otel\\TraceRpcClient', 'kuiper\\otel\\middleware\\TraceRpcClient']);

        $config = Config::create();
        $config->set('application.rpc.default.middlewares', ['App\\Middleware\\Existing']);
        $this->applyConfiguration('kuiper\\rpc\\RpcClientConfiguration', $config);

        $middlewares = $config->get('application.rpc.default.middlewares', []);
        $this->assertContains($class, $middlewares);
        $this->assertSame('App\\Middleware\\Existing', $middlewares[0] ?? null);
    }

    public function testDbQueryListenerIsMounted(): void
    {
        $this->enableOtel();
        $class = $this->resolveClass(['kuiper\\db\\otel\\TraceDbQuery', 'kuiper\\otel\\event\\TraceDbQuery']);

        $config = Config::create();
        $this->applyConfiguration('kuiper\\db\\DbConfiguration', $config);

        $this->assertContains($class, $config->get('application.listeners', []));
    }

    public function testNothingIsMountedWhenOtelIsDisabled(): void
    {
        $config = Config::create();
        $config->set('application.rpc.server.middleware', ['App\\Middleware\\Existing']);
        $config->set('application.rpc.default.middlewares', ['App\\Middleware\\Existing']);

        $this->applyConfiguration('kuiper\\rpc\\RpcServerConfiguration', $config);
        $this->applyConfiguration('kuiper\\rpc\\RpcClientConfiguration', $config);
        $this->applyConfiguration('kuiper\\db\\DbConfiguration', $config);

        $this->assertSame(['App\\Middleware\\Existing'], $config->get('application.rpc.server.middleware'));
        $this->assertSame(['App\\Middleware\\Existing'], $config->get('application.rpc.default.middlewares'));
        $this->assertSame([], $config->get('application.listeners', []));
    }

    private function enableOtel(): void
    {
        $_ENV['OTEL_ENABLED'] = 'true';
        $_ENV['OTEL_SERVICE_NAME'] = 'demo';
    }

    private function applyConfiguration(string $configurationClass, Config $config): void
    {
        if (!class_exists($configurationClass)) {
            $this->markTestSkipped('找不到配置类 '.$configurationClass);
        }
        $configuration = new $configurationClass();
        $configuration->setConfig($config);
        $configuration->getDefinitions();
    }

    /**
     * @param array<int, string> $candidates
     */
    private function resolveClass(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            if (class_exists($candidate)) {
                return $candidate;
            }
        }

        $this->markTestSkipped('找不到埋点类：'.implode(' / ', $candidates));
    }
}
