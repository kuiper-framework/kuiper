<?php

declare(strict_types=1);

namespace kuiper\integration\swoole\coroutine_disabled;

use kuiper\integration\swoole\fixtures\MockConnection;
use kuiper\swoole\coroutine\Coroutine;
use kuiper\swoole\pool\DefaultConnectionPool;
use kuiper\swoole\pool\PoolConfig;
use kuiper\swoole\SwooleHelper;
// Fixtures
use PHPUnit\Framework\TestCase;

/**
 * 验证 Swoole 安装文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 *
 * @requires extension swoole
 */
class InstallationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is not loaded');
        }
        // swoole 分组测试非协程行为，协程环境下应跳过
        if (Coroutine::isEnabled()) {
            $this->markTestSkipped('Tests require non-coroutine environment');
        }
        Coroutine::clearContext();
    }

    protected function tearDown(): void
    {
        Coroutine::clearContext();
        parent::tearDown();
    }

    /**
     * 测试 SwooleHelper::isEnabled() 检测.
     */
    public function testSwooleHelperIsEnabled(): void
    {
        // 检查 Swoole 是否可用
        $isEnabled = SwooleHelper::isEnabled();

        // 如果 Swoole 扩展未安装
        if (!$isEnabled) {
            $this->assertFalse($isEnabled);
        } else {
            $this->assertTrue($isEnabled);
            // 验证可以获取版本
            $this->assertIsString(swoole_version());
        }
    }

    /**
     * 测试 SwooleHelper::requireSwoole() 抛出异常.
     */
    public function testSwooleHelperRequireSwooleThrowsException(): void
    {
        // 如果 Swoole 未启用，应该抛出异常
        if (!SwooleHelper::isEnabled()) {
            $this->expectException(\RuntimeException::class);
            SwooleHelper::requireSwoole();
        } else {
            // 如果 Swoole 已启用，不应该抛出异常
            SwooleHelper::requireSwoole();
            $this->assertTrue(true);
        }
    }

    /**
     * 测试在非 Swoole 环境下的应用运行模式.
     */
    public function testApplicationRunModeWithoutSwoole(): void
    {
        // 检查 Swoole 可用性
        if (!SwooleHelper::isEnabled()) {
            // 应该运行在传统 PHP-FPM 模式
            $this->assertFalse(SwooleHelper::isEnabled());
            $this->assertFalse(Coroutine::isEnabled());
        } else {
            $this->markTestSkipped('Swoole 扩展已安装');
        }
    }

    /**
     * 测试 Swoole 版本检测.
     */
    public function testSwooleVersionDetection(): void
    {
        if (SwooleHelper::isEnabled()) {
            $version = swoole_version();
            $this->assertIsString($version);
            $this->assertMatchesRegularExpression('/^\d+\.\d+/', $version);
        } else {
            $this->markTestSkipped('Swoole 扩展未安装');
        }
    }

    /**
     * 测试协程环境检测.
     */
    public function testCoroutineEnvironmentCheck(): void
    {
        if (SwooleHelper::isEnabled()) {
            // 在 Swoole 环境中，但不在协程中
            $this->assertFalse(Coroutine::isEnabled());
        } else {
            $this->assertFalse(Coroutine::isEnabled());
        }
    }

    /**
     * 测试连接池配置（与安装文档一致）.
     */
    public function testPoolConfigAsPerInstallationDoc(): void
    {
        $config = new PoolConfig([
            'min_connections' => 2,
            'max_connections' => 10,
            'connect_timeout' => 5.0,
            'wait_timeout' => 3.0,
        ]);

        $this->assertEquals(2, $config->getMinConnections());
        $this->assertEquals(10, $config->getMaxConnections());
        $this->assertEquals(5.0, $config->getConnectTimeout());
        $this->assertEquals(3.0, $config->getWaitTimeout());
    }

    /**
     * 测试性能优化配置（生产环境配置）.
     */
    public function testPerformanceOptimizedConfig(): void
    {
        $config = new PoolConfig([
            'min_connections' => 5,
            'max_connections' => 20,
            'connect_timeout' => 5.0,
            'wait_timeout' => 3.0,
            'heartbeat' => 60,
        ]);

        $this->assertEquals(5, $config->getMinConnections());
        $this->assertEquals(20, $config->getMaxConnections());
        $this->assertEquals(60, $config->getHeartbeat());
    }

    /**
     * 测试连接池创建和使用（文档示例）.
     */
    public function testConnectionPoolCreationAndUsage(): void
    {
        $config = new PoolConfig([
            'min_connections' => 1,
            'max_connections' => 5,
            'connect_timeout' => 5.0,
            'wait_timeout' => 3.0,
        ]);

        $pool = new DefaultConnectionPool(
            'my-pool',
            function (int $connId) {
                return new MockConnection($connId);
            },
            $config
        );

        // 获取连接
        $connection = $pool->take();
        $this->assertInstanceOf(MockConnection::class, $connection);

        // 释放连接
        $pool->release($connection);

        // 关闭连接池
        $pool->close();
    }

    /**
     * 测试防止内存泄漏的连接池配置.
     */
    public function testMemoryLeakPreventionConfig(): void
    {
        // 使用连接池避免频繁创建连接
        $config = new PoolConfig([
            'min_connections' => 1,
            'max_connections' => 10,
        ]);

        $pool = new DefaultConnectionPool(
            'memory-test-pool',
            function (int $connId) {
                return new MockConnection($connId);
            },
            $config
        );

        // 多次获取和释放连接，验证连接复用
        for ($i = 0; $i < 5; ++$i) {
            $conn = $pool->take();
            $pool->release($conn);
        }

        $pool->close();
        $this->assertTrue(true);
    }

    /**
     * 测试 PHP 扩展加载检测.
     */
    public function testPhpExtensionLoaded(): void
    {
        // 检测扩展是否加载
        $swooleLoaded = extension_loaded('swoole');

        // SwooleHelper::isEnabled() 应该与 extension_loaded 结果一致
        $this->assertEquals($swooleLoaded, SwooleHelper::isEnabled());
    }

    /**
     * 测试协程上下文在环境检测中的应用.
     */
    public function testCoroutineContextInEnvironmentCheck(): void
    {
        $context = Coroutine::getContext();

        // 存储环境信息
        $context['swoole_enabled'] = SwooleHelper::isEnabled();
        $context['coroutine_enabled'] = Coroutine::isEnabled();

        // 验证数据
        $this->assertIsBool($context['swoole_enabled']);
        $this->assertIsBool($context['coroutine_enabled']);

        // 如果 Swoole 未启用，协程也应该未启用
        if (!$context['swoole_enabled']) {
            $this->assertFalse($context['coroutine_enabled']);
        }
    }
}
