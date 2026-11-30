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
 * 验证 Swoole 模块索引文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 *
 * @requires extension swoole
 */
class IndexTest extends TestCase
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
     * 测试 SwooleHelper::isEnabled() 检测 Swoole 扩展.
     */
    public function testSwooleHelperIsEnabled(): void
    {
        // 检测结果取决于当前环境是否安装了 Swoole 扩展
        $isEnabled = SwooleHelper::isEnabled();

        // 应该返回布尔值
        $this->assertIsBool($isEnabled);

        // 如果 Swoole 扩展未安装，应该返回 false
        if (!extension_loaded('swoole')) {
            $this->assertFalse($isEnabled);
        }
    }

    /**
     * 测试协程环境检测.
     */
    public function testCoroutineEnvironmentDetection(): void
    {
        // 在非协程环境中，Coroutine::isEnabled() 应该返回 false
        $this->assertFalse(Coroutine::isEnabled());
    }

    /**
     * 测试在非协程环境中获取协程 ID.
     */
    public function testGetCoroutineIdInNonCoroutine(): void
    {
        // 在非协程环境中，协程 ID 应该为 0
        $coroutineId = Coroutine::getCoroutineId();

        $this->assertEquals(0, $coroutineId);

        // 根据环境输出不同的消息
        if (Coroutine::isEnabled()) {
            $this->assertGreaterThan(0, $coroutineId);
        } else {
            $this->assertEquals(0, $coroutineId);
        }
    }

    /**
     * 测试连接池基本配置.
     */
    public function testConnectionPoolConfiguration(): void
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
     * 测试连接池创建和使用.
     */
    public function testConnectionPoolUsage(): void
    {
        $config = new PoolConfig([
            'min_connections' => 1,
            'max_connections' => 5,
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
     * 测试协程上下文基本使用.
     */
    public function testCoroutineContext(): void
    {
        // 获取上下文
        $context = Coroutine::getContext();

        // 存储数据
        $context['userId'] = 123;
        $context['requestId'] = 'test-123';

        // 验证数据
        $this->assertEquals(123, $context['userId']);
        $this->assertEquals('test-123', $context['requestId']);
    }

    /**
     * 测试延迟执行注册.
     */
    public function testDeferRegistration(): void
    {
        // 在非协程环境中，defer 使用 register_shutdown_function
        // 这里只验证可以成功注册而不抛出异常
        $deferredExecuted = false;

        Coroutine::defer(function () use (&$deferredExecuted) {
            $deferredExecuted = true;
        });

        // 在非协程环境中，defer 不会立即执行
        $this->assertFalse($deferredExecuted);
    }

    /**
     * 测试连接池配置合理性验证
     */
    public function testConnectionPoolConfigValidation(): void
    {
        // 测试合理的配置
        $validConfig = new PoolConfig([
            'min_connections' => 5,
            'max_connections' => 20,
            'connect_timeout' => 5.0,
            'wait_timeout' => 3.0,
        ]);

        $this->assertEquals(5, $validConfig->getMinConnections());
        $this->assertEquals(20, $validConfig->getMaxConnections());

        // 测试不合理的配置会抛出异常
        $this->expectException(\InvalidArgumentException::class);
        new PoolConfig([
            'max_connections' => 10001, // 超过最大值 10000
        ]);
    }

    /**
     * 测试连接池上下文管理.
     */
    public function testPoolContextManagement(): void
    {
        $context = Coroutine::getContext();

        // 存储连接池相关信息
        $context['pool_name'] = 'test-pool';
        $context['pool_stats'] = [
            'active' => 1,
            'idle' => 4,
        ];

        $this->assertEquals('test-pool', $context['pool_name']);
        $this->assertIsArray($context['pool_stats']);
        $this->assertEquals(1, $context['pool_stats']['active']);
        $this->assertEquals(4, $context['pool_stats']['idle']);
    }

    /**
     * 测试在非协程环境中的降级处理.
     */
    public function testFallbackInNonCoroutineEnvironment(): void
    {
        // 在非协程环境中，应该使用传统的 PHP 方式
        if (!Coroutine::isEnabled()) {
            // 使用进程 ID 替代协程 ID
            $processId = getmypid();
            $this->assertGreaterThan(0, $processId);

            // 使用 register_shutdown_function 替代 defer
            $shutdownRegistered = false;
            register_shutdown_function(function () use (&$shutdownRegistered) {
                $shutdownRegistered = true;
            });

            // shutdown 函数在脚本结束时才执行
            $this->assertFalse($shutdownRegistered);
        } else {
            $this->markTestSkipped('在协程环境中运行');
        }
    }

    /**
     * 测试连接池错误处理.
     */
    public function testConnectionPoolErrorHandling(): void
    {
        $config = new PoolConfig([
            'min_connections' => 0,
            'max_connections' => 1,
            'wait_timeout' => 0.1,
        ]);

        $pool = new DefaultConnectionPool(
            'test-pool',
            function (int $connId) {
                return new MockConnection($connId);
            },
            $config
        );

        // 正常使用应该没问题
        $conn = $pool->take();
        $this->assertInstanceOf(MockConnection::class, $conn);
        $pool->release($conn);

        $pool->close();
    }

    /**
     * 测试 Swoole 模块架构组件存在性.
     */
    public function testModuleArchitecture(): void
    {
        // 验证核心类存在
        $this->assertTrue(class_exists(SwooleHelper::class));
        $this->assertTrue(class_exists(Coroutine::class));
        $this->assertTrue(class_exists(PoolConfig::class));
        $this->assertTrue(class_exists(DefaultConnectionPool::class));
    }
}
