<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\otel;

use kuiper\helper\Config;
use kuiper\rpc\otel\RpcTraceSupport;
use PHPUnit\Framework\TestCase;

class RpcTraceSupportTest extends TestCase
{
    private string|false $previousOtelEnabled;

    private string|false $previousInstrumentationEnabled;

    protected function setUp(): void
    {
        if (!class_exists(\kuiper\otel\Telemetry::class)) {
            $this->markTestSkipped('kuiper/otel is not available');
        }
        $this->previousOtelEnabled = getenv('OTEL_ENABLED');
        $this->previousInstrumentationEnabled = getenv('OTEL_INSTRUMENTATION_RPC_ENABLED');
        putenv('OTEL_ENABLED=true');
        putenv('OTEL_INSTRUMENTATION_RPC_ENABLED=true');
    }

    protected function tearDown(): void
    {
        $this->restoreEnv('OTEL_ENABLED', $this->previousOtelEnabled);
        $this->restoreEnv('OTEL_INSTRUMENTATION_RPC_ENABLED', $this->previousInstrumentationEnabled);
    }

    private function restoreEnv(string $name, string|false $value): void
    {
        if (false === $value) {
            putenv($name);

            return;
        }
        putenv($name.'='.$value);
    }

    public function testLegacySingularMiddlewareKeyIsMigrated(): void
    {
        // 用户旧配置用的是服务端历史单数键 middleware；写入复数键前必须先迁移，
        // 否则读取端（复数键优先）会把旧中间件静默挤出
        $config = Config::create([
            'application' => [
                'rpc' => [
                    'server' => [
                        'middleware' => ['App\\LegacyMiddleware'],
                    ],
                ],
            ],
        ]);

        RpcTraceSupport::registerOtelMiddleware(
            $config,
            'server',
            'middlewares',
            'kuiper\\rpc\\otel\\TraceRpcServer',
            true,
            'middleware'
        );

        $this->assertSame(
            ['kuiper\\rpc\\otel\\TraceRpcServer', 'App\\LegacyMiddleware'],
            $config->get('application.rpc.server.middlewares')
        );
    }

    public function testExistingPluralKeyIsNotOverwrittenByLegacyKey(): void
    {
        // 复数键已存在时以复数键为准，不做迁移
        $config = Config::create([
            'application' => [
                'rpc' => [
                    'server' => [
                        'middlewares' => ['App\\CurrentMiddleware'],
                        'middleware' => ['App\\LegacyMiddleware'],
                    ],
                ],
            ],
        ]);

        RpcTraceSupport::registerOtelMiddleware(
            $config,
            'server',
            'middlewares',
            'kuiper\\rpc\\otel\\TraceRpcServer',
            true,
            'middleware'
        );

        $this->assertSame(
            ['kuiper\\rpc\\otel\\TraceRpcServer', 'App\\CurrentMiddleware'],
            $config->get('application.rpc.server.middlewares')
        );
    }

    public function testRegistrationIsIdempotent(): void
    {
        $config = Config::create([]);

        RpcTraceSupport::registerOtelMiddleware(
            $config,
            'server',
            'middlewares',
            'kuiper\\rpc\\otel\\TraceRpcServer',
            true,
            'middleware'
        );
        RpcTraceSupport::registerOtelMiddleware(
            $config,
            'server',
            'middlewares',
            'kuiper\\rpc\\otel\\TraceRpcServer',
            true,
            'middleware'
        );

        $this->assertSame(
            ['kuiper\\rpc\\otel\\TraceRpcServer'],
            $config->get('application.rpc.server.middlewares')
        );
    }
}
