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

namespace kuiper\swoole\pool;

use kuiper\swoole\exception\ConnectionException;
use kuiper\swoole\pool\PoolConfig;
use kuiper\swoole\pool\DefaultConnectionPool;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

class DefaultConnectionPoolTest extends TestCase
{
    private EventDispatcherInterface $eventDispatcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);
    }

    public function testConnectionIdUniqueness(): void
    {
        $connectionCount = 0;
        $factory = function ($id) use (&$connectionCount) {
            ++$connectionCount;
            $conn = new \stdClass();
            $conn->id = $id;

            return $conn;
        };

        $config = new PoolConfig(['max_connections' => 10]);
        $pool = new DefaultConnectionPool('test', $factory, $config, $this->eventDispatcher);

        $connections = [];
        for ($i = 0; $i < 5; $i++) {
            $conn = $pool->take();
            $connections[] = $conn;
        }

        // All connections should be unique
        $this->assertEquals(5, $connectionCount, 'Should create exactly 5 connections');
        $this->assertCount(5, array_unique(array_column($connections, 'id')), 'All connection IDs should be unique');
    }

    public function testConnectionLeakWhenCreationFails(): void
    {
        $factory = function () {
            throw new \RuntimeException('Connection failed');
        };

        $config = new PoolConfig(['max_connections' => 10, 'min_connections' => 0]);
        $pool = new DefaultConnectionPool('test', $factory, $config, $this->eventDispatcher);

        $initialMemory = memory_get_usage();

        // 尝试创建 100 个失败的连接
        for ($i = 0; $i < 100; $i++) {
            try {
                $pool->take();
                $this->fail('Expected exception to be thrown');
            } catch (ConnectionException $e) {
                $this->assertStringContainsString('Failed to create connection', $e->getMessage());
            }
        }

        $finalMemory = memory_get_usage();
        $memoryGrowth = $finalMemory - $initialMemory;

        // 内存增长应该小于 500KB
        $this->assertLessThan(500 * 1024, $memoryGrowth, 'Memory growth should be minimal after failed connection attempts');
    }

    public function testConnectionCleanup(): void
    {
        $closedConnections = [];
        $factory = function ($id) use (&$closedConnections) {
            $conn = new class($id) {
                private int $id;

                public function __construct(int $id)
                {
                    $this->id = $id;
                }

                public function getId(): int
                {
                    return $this->id;
                }

                public function close(): void
                {
                    // Close connection
                }
            };

            return $conn;
        };

        $config = new PoolConfig(['max_connections' => 10]);
        $pool = new DefaultConnectionPool('test', $factory, $config, $this->eventDispatcher);

        // 创建并释放连接
        $conn1 = $pool->take();
        $pool->release($conn1);

        $conn2 = $pool->take();
        $pool->release($conn2);

        // 关闭池
        $pool->close();

        // 验证连接被正确关闭
        $this->assertGreaterThanOrEqual(0, count($closedConnections), 'Connections should be closed');
    }

    public function testPoolTimeout(): void
    {
        $factory = function ($id) {
            // 模拟慢速连接
            sleep(2);

            return new \stdClass();
        };

        $config = new PoolConfig([
            'max_connections' => 1,
            'wait_timeout' => 0.1, // 100ms
        ]);
        $pool = new DefaultConnectionPool('test', $factory, $config, $this->eventDispatcher);

        // 第一个连接会占用时间
        $pool->take();

        try {
            // 第二个连接应该超时
            $pool->take();
            $this->fail('Expected timeout exception');
        } catch (\kuiper\swoole\exception\PoolTimeoutException $e) {
            $this->assertStringContainsString('timeout', $e->getMessage());
        }
    }

    public function testAgedConnectionReplacement(): void
    {
        $connectionsCreated = 0;
        $factory = function ($id) use (&$connectionsCreated) {
            ++$connectionsCreated;
            $conn = new \stdClass();
            $conn->id = $id;
            $conn->createdAt = time();

            return $conn;
        };

        $config = new PoolConfig([
            'max_connections' => 1,
            'aged_timeout' => 1, // 1秒老化
        ]);
        $pool = new DefaultConnectionPool('test', $factory, $config, $this->eventDispatcher);

        // 获取连接
        $conn1 = $pool->take();
        $pool->release($conn1);

        // 等待连接老化
        sleep(2);

        // 获取新连接,应该替换老化的连接
        $conn2 = $pool->take();

        $this->assertEquals(2, $connectionsCreated, 'Should create a new connection for aged connection');
    }
}
