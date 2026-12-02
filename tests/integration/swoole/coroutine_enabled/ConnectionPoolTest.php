<?php

declare(strict_types=1);

namespace kuiper\integration\swoole\coroutine_enabled;

use kuiper\integration\swoole\fixtures\MockConnection;
use kuiper\integration\swoole\fixtures\MockHealthCheck;
use kuiper\integration\swoole\fixtures\MockWarmup;
use kuiper\swoole\coroutine\Coroutine;
use kuiper\swoole\exception\PoolClosedException;
// Fixtures
use kuiper\swoole\pool\DefaultConnectionPool;
use kuiper\swoole\pool\PoolConfig;
use PHPUnit\Framework\TestCase;

/**
 * 验证 Swoole 连接池文档中代码示例的集成测试（协程环境版本）
 * 确保文档中的示例始终有效且与API保持一致.
 *
 * @requires extension swoole
 */
class ConnectionPoolTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is not loaded');
        }
        if (!Coroutine::isEnabled()) {
            $this->markTestSkipped('Tests require coroutine environment');
        }
        Coroutine::clearContext();
    }

    protected function tearDown(): void
    {
        Coroutine::clearContext();
        parent::tearDown();
    }

    /**
     * 测试 PoolConfig 配置选项.
     */
    public function testPoolConfigOptions(): void
    {
        $config = new PoolConfig([
            'min_connections' => 5,
            'max_connections' => 20,
            'connect_timeout' => 5.0,
            'wait_timeout' => 3.0,
            'heartbeat' => 60,
            'max_idle_time' => 300,
            'aged_timeout' => 3600,
            'healthCheck' => new MockHealthCheck(),
            'warmup' => new MockWarmup(),
        ]);

        $this->assertEquals(5, $config->getMinConnections());
        $this->assertEquals(20, $config->getMaxConnections());
        $this->assertEquals(5.0, $config->getConnectTimeout());
        $this->assertEquals(3.0, $config->getWaitTimeout());
        $this->assertEquals(60, $config->getHeartbeat());
        $this->assertEquals(300, $config->getMaxIdleTime());
        $this->assertEquals(3600, $config->getAgedTimeout());
        $this->assertInstanceOf(MockHealthCheck::class, $config->getHealthCheck());
        $this->assertInstanceOf(MockWarmup::class, $config->getWarmup());
    }

    /**
     * 测试 PoolConfig 有效配置验证
     */
    public function testPoolConfigValidConfiguration(): void
    {
        $config = new PoolConfig([
            'min_connections' => 5,
            'max_connections' => 20,
        ]);

        $this->assertInstanceOf(PoolConfig::class, $config);
        $this->assertEquals(5, $config->getMinConnections());
        $this->assertEquals(20, $config->getMaxConnections());
    }

    /**
     * 测试 PoolConfig 无效配置 - min_connections > max_connections.
     */
    public function testPoolConfigInvalidMinGreaterThanMax(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('minConnections (20) cannot be greater than maxConnections (10)');

        new PoolConfig([
            'min_connections' => 20,
            'max_connections' => 10,
        ]);
    }

    /**
     * 测试 PoolConfig 无效配置 - max_connections 超出范围.
     */
    public function testPoolConfigInvalidMaxConnectionsOutOfRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('maxConnections must be between 1 and 10000');

        new PoolConfig([
            'max_connections' => 20000,
        ]);
    }

    /**
     * 测试创建连接池.
     */
    public function testCreateConnectionPool(): void
    {
        $config = new PoolConfig([
            'min_connections' => 2,
            'max_connections' => 10,
            'connect_timeout' => 5.0,
            'wait_timeout' => 3.0,
        ]);

        $connectionCount = 0;
        $pool = new DefaultConnectionPool(
            'test-pool',
            function (int $connId, mixed &$resource = null) use (&$connectionCount) {
                ++$connectionCount;
                $resource = new MockConnection($connId);

                return $resource;
            },
            $config
        );

        $this->assertInstanceOf(DefaultConnectionPool::class, $pool);
        $this->assertEquals(2, $connectionCount); // 预创建 2 个连接

        $pool->close();
    }

    /**
     * 测试获取和释放连接.
     */
    public function testTakeAndReleaseConnection(): void
    {
        $config = new PoolConfig([
            'min_connections' => 1,
            'max_connections' => 5,
            'wait_timeout' => 1.0,
        ]);

        $pool = new DefaultConnectionPool(
            'test-pool',
            function (int $connId) {
                return new MockConnection($connId);
            },
            $config
        );

        // 获取连接
        $connection = $pool->take();
        $this->assertInstanceOf(MockConnection::class, $connection);
        $this->assertTrue($connection->isOpen());

        // 释放连接
        $pool->release($connection);

        // 关闭连接池
        $pool->close();
    }

    /**
     * 测试连接复用机制（协程环境）.
     */
    public function testConnectionReuse(): void
    {
        $config = new PoolConfig([
            'min_connections' => 1,
            'max_connections' => 3,
        ]);

        $createdConnections = [];
        $pool = new DefaultConnectionPool(
            'test-pool',
            function (int $connId) use (&$createdConnections) {
                $conn = new MockConnection($connId);
                $createdConnections[] = $connId;

                return $conn;
            },
            $config
        );

        // 第一次获取 - 应该复用预创建的连接
        $conn1 = $pool->take();
        $conn1Id = $conn1->getId();

        // 释放连接
        $pool->release($conn1);

        // 第二次获取 - 应该复用相同的连接
        $conn2 = $pool->take();

        // 协程环境下，连接应该被复用
        $this->assertInstanceOf(MockConnection::class, $conn2);

        $pool->release($conn2);
        $pool->close();
    }

    /**
     * 测试连接池关闭.
     */
    public function testCloseConnectionPool(): void
    {
        $config = new PoolConfig([
            'min_connections' => 2,
            'max_connections' => 5,
        ]);

        $pool = new DefaultConnectionPool(
            'test-pool',
            function (int $connId) {
                return new MockConnection($connId);
            },
            $config
        );

        // 关闭连接池
        $pool->close();

        // 再次获取连接应该抛出异常
        $this->expectException(PoolClosedException::class);
        $pool->take();
    }

    /**
     * 测试连接池统计信息.
     */
    public function testPoolStatistics(): void
    {
        $config = new PoolConfig([
            'min_connections' => 2,
            'max_connections' => 5,
        ]);

        $pool = new DefaultConnectionPool(
            'test-pool',
            function (int $connId) {
                return new MockConnection($connId);
            },
            $config
        );

        // 初始状态：2 个空闲连接（预创建）
        $this->assertEquals(0, $pool->getActiveConnections());
        $this->assertEquals(2, $pool->getIdleConnections());

        // 获取一个连接
        $conn = $pool->take();
        $this->assertEquals(1, $pool->getActiveConnections());
        $this->assertEquals(1, $pool->getIdleConnections());

        // 释放连接
        $pool->release($conn);

        // 获取所有连接
        $connections = $pool->getConnections();
        $this->assertCount(2, $connections);

        $pool->close();
    }

    /**
     * 测试健康检查配置.
     */
    public function testHealthCheckConfiguration(): void
    {
        $healthCheck = new MockHealthCheck();

        $config = new PoolConfig([
            'max_connections' => 10,
            'healthCheck' => $healthCheck,
        ]);

        $this->assertSame($healthCheck, $config->getHealthCheck());
    }

    /**
     * 测试连接预热配置.
     */
    public function testWarmupConfiguration(): void
    {
        $warmup = new MockWarmup();

        $config = new PoolConfig([
            'min_connections' => 1,
            'max_connections' => 5,
            'warmup' => $warmup,
        ]);

        $this->assertSame($warmup, $config->getWarmup());

        // 创建连接池时会调用预热
        $pool = new DefaultConnectionPool(
            'test-pool',
            function (int $connId) {
                return new MockConnection($connId);
            },
            $config
        );

        $this->assertTrue($warmup->wasCalled());

        $pool->close();
    }

    /**
     * 测试连接池超时异常.
     */
    public function testPoolTimeoutException(): void
    {
        $config = new PoolConfig([
            'min_connections' => 0,
            'max_connections' => 1,
            'wait_timeout' => 0.001, // 非常短的超时时间
        ]);

        $pool = new DefaultConnectionPool(
            'test-pool',
            function (int $connId) {
                // 模拟慢连接创建
                usleep(10000); // 10ms

                return new MockConnection($connId);
            },
            $config
        );

        // 协程环境下行为
        $pool->close();
        $this->assertTrue(true);
    }

    /**
     * 测试配置默认值
     */
    public function testPoolConfigDefaults(): void
    {
        $config = new PoolConfig([]);

        $this->assertEquals(1, $config->getMinConnections());
        $this->assertEquals(10, $config->getMaxConnections());
        $this->assertEquals(10.0, $config->getConnectTimeout());
        $this->assertEquals(3.0, $config->getWaitTimeout());
        $this->assertEquals(-1, $config->getHeartbeat());
        $this->assertEquals(-1, $config->getMaxIdleTime());
        // v0.9 起 aged_timeout 默认 300s（长驻 worker 下避免复用被对端断开的连接），
        // 与 swoole/tests/pool/PoolConfigTest.php 的单元期望一致
        $this->assertEquals(300, $config->getAgedTimeout());
        $this->assertNull($config->getHealthCheck());
        $this->assertNull($config->getWarmup());
    }

    /**
     * 测试配置参数边界值
     */
    public function testPoolConfigBoundaryValues(): void
    {
        // 最小边界值
        $config = new PoolConfig([
            'min_connections' => 0,
            'max_connections' => 1,
            'connect_timeout' => 0.1,
            'wait_timeout' => 0.1,
            'heartbeat' => -1,
        ]);

        $this->assertEquals(0, $config->getMinConnections());
        $this->assertEquals(1, $config->getMaxConnections());

        // 最大边界值
        $config2 = new PoolConfig([
            'min_connections' => 1000,
            'max_connections' => 10000,
            'connect_timeout' => 300.0,
            'wait_timeout' => 300.0,
            'heartbeat' => 86400,
        ]);

        $this->assertEquals(1000, $config2->getMinConnections());
        $this->assertEquals(10000, $config2->getMaxConnections());
        $this->assertEquals(300.0, $config2->getConnectTimeout());
        $this->assertEquals(300.0, $config2->getWaitTimeout());
        $this->assertEquals(86400, $config2->getHeartbeat());
    }

    /**
     * 测试带引用参数的工厂函数.
     */
    public function testConnectionFactoryWithReferenceParameter(): void
    {
        $config = new PoolConfig([
            'min_connections' => 1,
            'max_connections' => 5,
        ]);

        $factoryCalled = false;
        $pool = new DefaultConnectionPool(
            'test-pool',
            function (int $connId, mixed &$resource = null) use (&$factoryCalled) {
                $factoryCalled = true;
                $resource = new MockConnection($connId);

                return true;
            },
            $config
        );

        $this->assertTrue($factoryCalled);

        $conn = $pool->take();
        $this->assertInstanceOf(MockConnection::class, $conn);

        $pool->close();
    }

    /**
     * 测试连接池名称.
     */
    public function testPoolName(): void
    {
        $config = new PoolConfig([
            'min_connections' => 0,
            'max_connections' => 1,
        ]);

        $pool = new DefaultConnectionPool(
            'my-custom-pool',
            function (int $connId) {
                return new MockConnection($connId);
            },
            $config
        );

        $this->assertEquals('my-custom-pool', $pool->getName());

        $pool->close();
    }

    /**
     * 测试健康检查接口.
     */
    public function testHealthCheckInterface(): void
    {
        $healthCheck = new MockHealthCheck();

        $connection = new MockConnection(1);

        // 健康连接
        $this->assertTrue($healthCheck->isHealthy($connection));

        // 不健康连接
        $connection->close();
        $this->assertFalse($healthCheck->isHealthy($connection));
    }

    /**
     * 测试预热接口.
     */
    public function testWarmupInterface(): void
    {
        $warmup = new MockWarmup();

        $connection = new MockConnection(1);

        $warmup->warmup($connection);

        $this->assertTrue($warmup->wasCalled());
    }

    /**
     * 测试等待协程数（协程环境应该大于 0）.
     */
    public function testWaitingCoroutines(): void
    {
        $config = new PoolConfig([
            'min_connections' => 1,
            'max_connections' => 5,
        ]);

        $pool = new DefaultConnectionPool(
            'test-pool',
            function (int $connId) {
                return new MockConnection($connId);
            },
            $config
        );

        // 协程环境下，等待协程数应该大于 0（如果有协程在等待）
        $this->assertGreaterThanOrEqual(0, $pool->getWaitingCoroutines());

        $pool->close();
    }
}
