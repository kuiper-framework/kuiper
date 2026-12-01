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
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerAwareInterface;

class SingleConnectionPoolTest extends TestCase
{
    public function testConstructor(): void
    {
        $factory = function () {
            return new \stdClass();
        };
        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test-pool', $factory, $config);

        $this->assertEquals('test-pool', $pool->getName());
        $this->assertInstanceOf(LoggerAwareInterface::class, $pool);
    }

    public function testTakeCreatesConnection(): void
    {
        $factory = function ($id) {
            $conn = new \stdClass();
            $conn->id = $id;

            return $conn;
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('db', $factory, $config);

        $connection = $pool->take();

        $this->assertIsObject($connection);
        $this->assertObjectHasProperty('id', $connection);
    }

    public function testTakeReturnsSameConnection(): void
    {
        $factory = function ($id) {
            $conn = new \stdClass();
            $conn->id = $id;

            return $conn;
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('db', $factory, $config);

        $conn1 = $pool->take();
        $conn2 = $pool->take();

        $this->assertSame($conn1, $conn2, 'Should return the same connection instance');
    }

    public function testReleaseDoesNothing(): void
    {
        $factory = function () {
            return new \stdClass();
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('db', $factory, $config);

        $connection = $pool->take();

        // Release should not throw
        $pool->release($connection);

        // Connection should still be available
        $conn2 = $pool->take();
        $this->assertSame($connection, $conn2);
    }

    public function testGetName(): void
    {
        $names = ['db', 'cache', 'redis', 'rpc'];

        foreach ($names as $name) {
            $factory = function () {
                return new \stdClass();
            };

            $config = new PoolConfig();
            $pool = new SingleConnectionPool($name, $factory, $config);

            $this->assertEquals($name, $pool->getName());
        }
    }

    public function testGetConnectionsWhenEmpty(): void
    {
        $factory = function () {
            return new \stdClass();
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        $connections = $pool->getConnections();

        $this->assertIsArray($connections);
        $this->assertEmpty($connections);
    }

    public function testGetConnectionsAfterTake(): void
    {
        $factory = function ($id) {
            $conn = new \stdClass();
            $conn->id = $id;

            return $conn;
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        $connection = $pool->take();
        $connections = $pool->getConnections();

        $this->assertIsArray($connections);
        $this->assertCount(1, $connections);
        $this->assertSame($connection, $connections[0]);
    }

    public function testCloseClosesConnection(): void
    {
        $closed = false;
        $factory = function () use (&$closed) {
            // 原测试用 stdClass 的 close 闭包属性（callable property）模拟资源，
            // 固化了 Connection::close() 对"名为 close 的可调用属性"的投机性探测；
            // 真实资源类型（Redis/PDO/Swoole\Client）都以方法而非闭包属性提供
            // close，且 property_exists + is_callable 会在带 __get 的类上触发副作用，
            // 该探测分支已删除，测试改为标准方法形式
            $conn = new class(function () use (&$closed): void {
                $closed = true;
            }) {
                public function __construct(private readonly \Closure $onClose)
                {
                }

                public function close(): void
                {
                    ($this->onClose)();
                }
            };

            return $conn;
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        $pool->take();
        $pool->close();

        $this->assertTrue($closed);
    }

    public function testCloseMultipleTimes(): void
    {
        $closeCount = 0;
        $factory = function () use (&$closeCount) {
            // 同 testCloseClosesConnection：原断言依赖已删除的 callable 属性探测分支
            $conn = new class(function () use (&$closeCount): void {
                ++$closeCount;
            }) {
                public function __construct(private readonly \Closure $onClose)
                {
                }

                public function close(): void
                {
                    ($this->onClose)();
                }
            };

            return $conn;
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        $pool->take();
        $pool->close();
        $pool->close();
        $pool->close();

        // Connection should only be closed once
        $this->assertEquals(1, $closeCount);
    }

    public function testTakeAfterClose(): void
    {
        $factory = function ($id) {
            $conn = new \stdClass();
            $conn->id = $id;

            return $conn;
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        $conn1 = $pool->take();
        $id1 = $conn1->id;

        $pool->close();

        // Should throw exception when trying to take from closed pool
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage("Connection pool 'test' is closed");

        $pool->take();
    }

    public function testFactoryReturnsNull(): void
    {
        $factory = function ($id, &$conn) {
            $conn = null;

            return null;
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        $this->expectException(ConnectionException::class);
        // 原断言固化了"工厂返回 null 的已知异常被二次包装成
        // factoryFailed('Failed to create connection')"的缺陷，
        // 现在保留原始异常消息以反映真实失败原因
        $this->expectExceptionMessage('Connection factory returned null');

        $pool->take();
    }

    public function testFactoryThrowsException(): void
    {
        $factory = function () {
            throw new \RuntimeException('Connection failed');
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        // 工厂抛出的非 ConnectionException 异常仍包装为 factoryFailed，
        // 并使用真实分配的连接 id
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Failed to create connection for pool "test" (id: 1)');

        $pool->take();
    }

    /**
     * 工厂抛 \Error（如构造器 TypeError）同样要包装成 ConnectionException：
     * 只 catch (\Exception) 会把裸 Error 泄漏给调用方.
     */
    public function testFactoryThrowsErrorIsWrappedAsConnectionException(): void
    {
        $calls = 0;
        $factory = function () use (&$calls) {
            if (0 === $calls++) {
                throw new \Error('Type error inside factory');
            }
            $conn = new \stdClass();

            return $conn;
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        try {
            $pool->take();
            $this->fail('Expected ConnectionException');
        } catch (ConnectionException $e) {
            // 包装为 factoryFailed，且原始 Error 可追溯
            $this->assertStringContainsString('Failed to create connection for pool "test" (id: 1)', $e->getMessage());
            $this->assertSame('Type error inside factory', $e->getPrevious()?->getMessage());
        }
        // 抛错后锁必须已释放（finally 语义）：再次 take 仍可正常工作
        $this->assertNotNull($pool->take());
    }

    public function testAgedTimeoutIsDisabledByDefault(): void
    {
        $factory = function ($id) {
            return new \stdClass();
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        $conn1 = $pool->take();
        sleep(2); // Wait 2 seconds
        $conn2 = $pool->take();

        // Should return the same connection (no aged timeout)
        $this->assertSame($conn1, $conn2);
    }

    public function testAgedTimeoutReplacesOldConnection(): void
    {
        $factory = function ($id) {
            $conn = new \stdClass();
            $conn->id = $id;

            return $conn;
        };

        $config = new PoolConfig(['aged_timeout' => 1]);
        $pool = new SingleConnectionPool('test', $factory, $config);

        $conn1 = $pool->take();
        $id1 = $conn1->id;

        sleep(2); // Wait for connection to age

        $conn2 = $pool->take();
        $id2 = $conn2->id;

        // Should have replaced the aged connection
        $this->assertNotEquals($id1, $id2);
    }

    public function testSetLogger(): void
    {
        $factory = function () {
            return new \stdClass();
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        $logger = new class implements \Psr\Log\LoggerInterface {
            public function emergency(\Stringable|string $message, array $context = []): void
            {
            }

            public function alert(\Stringable|string $message, array $context = []): void
            {
            }

            public function critical(\Stringable|string $message, array $context = []): void
            {
            }

            public function error(\Stringable|string $message, array $context = []): void
            {
            }

            public function warning(\Stringable|string $message, array $context = []): void
            {
            }

            public function notice(\Stringable|string $message, array $context = []): void
            {
            }

            public function info(\Stringable|string $message, array $context = []): void
            {
            }

            public function debug(\Stringable|string $message, array $context = []): void
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
            }
        };

        $pool->setLogger($logger);

        // Logger should be set without error
        $this->addToAssertionCount(1);
    }

    public function testFactoryReceivesCorrectId(): void
    {
        $receivedId = null;
        $factory = function ($id) use (&$receivedId) {
            $receivedId = $id;

            return new \stdClass();
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        $pool->take();

        $this->assertIsInt($receivedId);
        $this->assertGreaterThan(0, $receivedId);
    }

    public function testConnectionIdIncrements(): void
    {
        $ids = [];
        $factory = function ($id) use (&$ids) {
            $ids[] = $id;

            return new \stdClass();
        };

        $config = new PoolConfig();

        // Create multiple pools
        $pool1 = new SingleConnectionPool('pool1', $factory, $config);
        $pool2 = new SingleConnectionPool('pool2', $factory, $config);
        $pool3 = new SingleConnectionPool('pool3', $factory, $config);

        $pool1->take();
        $pool2->take();
        $pool3->take();

        // Each pool should start ID from 1 (independent counters)
        $this->assertCount(3, $ids);
        $this->assertEquals([1, 1, 1], $ids, 'Each pool should start ID from 1');
    }
}
