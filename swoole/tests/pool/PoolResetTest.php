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

use kuiper\event\InMemoryEventDispatcher;
use PHPUnit\Framework\TestCase;
use Redis;

/**
 * Pool::reset() 的语义：关掉全部真实连接，池本身保持可用。
 *
 * worker 启动期间容器重建会在关闭 coroutine hooks 的状态下创建连接
 * （PDO / curl / redis），这些句柄在 hooks 恢复后无法在协程中使用，
 * 因此必须在 hooks 恢复之前丢弃，连接在下次 take() 时重建。
 */
class PoolResetTest extends TestCase
{
    public function testSimplePoolResetClosesConnectionsAndStaysUsable(): void
    {
        $closed = [];
        $pool = new SimplePool(
            'test',
            function ($connectionId) use (&$closed) {
                $connection = new FakeConnection($connectionId);

                return $connection;
            },
            new PoolConfig(),
            new InMemoryEventDispatcher()
        );

        $connection = $pool->take();
        $pool->release($connection);

        $pool->reset();

        // the connection is closed and dropped
        $this->assertTrue($connection->isClosed());

        // the pool is still usable and creates a fresh connection
        $new = $pool->take();
        $this->assertNotSame($connection, $new);
        $this->assertFalse($new->isClosed());
    }

    public function testSimplePoolResetDrainsIdleConnections(): void
    {
        $pool = new SimplePool(
            'test',
            function ($connectionId) {
                return new FakeConnection($connectionId);
            },
            new PoolConfig(),
            new InMemoryEventDispatcher()
        );

        $connection = $pool->take();
        $pool->release($connection);
        // the released connection sits in the channel
        $this->assertSame(1, $pool->getConnectionsCount());

        $pool->reset();

        $this->assertSame(0, $pool->getConnectionsCount());

        // the rebuilt channel stores and pops connections
        $new = $pool->take();
        $pool->release($new);
        $this->assertSame($new, $pool->take());
    }

    public function testSingleConnectionPoolReset(): void
    {
        $pool = new SingleConnectionPool(
            'test',
            function ($connectionId) {
                return new FakeConnection($connectionId);
            },
            new PoolConfig()
        );

        $connection = $pool->take();
        $pool->reset();

        $this->assertTrue($connection->isClosed());

        $new = $pool->take();
        $this->assertNotSame($connection, $new);
        $this->assertFalse($new->isClosed());
    }

    public function testPoolFactoryResetAllResetsEveryPool(): void
    {
        $factory = new PoolFactory(true);
        $pool1 = $factory->create('one', function ($connectionId) {
            return new FakeConnection($connectionId);
        });
        $pool2 = $factory->create('two', function ($connectionId) {
            return new FakeConnection($connectionId);
        });

        $connection1 = $pool1->take();
        $connection2 = $pool2->take();

        $factory->resetAll();

        $this->assertTrue($connection1->isClosed());
        $this->assertTrue($connection2->isClosed());
    }

    public function testDbConnectionIsRebuiltAfterReset(): void
    {
        if (null === $this->createPdo()) {
            $this->markTestSkipped('MySQL 不可用');
        }

        $factory = new PoolFactory(true);
        $pool = $factory->create('db', function ($connectionId) {
            return new \PDO('mysql:host=mysql;port=3306', 'root', 'test', [
                \PDO::ATTR_TIMEOUT => 3,
            ]);
        });

        $connection = $pool->take();
        $this->assertSame(1, (int) $connection->query('SELECT 1')->fetchColumn());
        $pool->release($connection);

        $pool->reset();

        $new = $pool->take();
        $this->assertNotSame($connection, $new, 'reset 后应重建 PDO 连接');
        $this->assertSame(1, (int) $new->query('SELECT 1')->fetchColumn());
    }

    public function testRedisConnectionIsRebuiltAfterReset(): void
    {
        if (!$this->canConnectRedis()) {
            $this->markTestSkipped('Redis 不可用');
        }

        $factory = new PoolFactory(true);
        $pool = $factory->create('redis', function ($connectionId) {
            $redis = new Redis();
            $redis->connect('redis', 6379, 2);

            return $redis;
        });

        $connection = $pool->take();
        $this->assertTrue((bool) $connection->ping());
        $pool->release($connection);

        $pool->reset();

        $new = $pool->take();
        $this->assertNotSame($connection, $new, 'reset 后应重建 Redis 连接');
        $this->assertTrue((bool) $new->ping());
    }

    private function createPdo(): ?\PDO
    {
        try {
            $pdo = new \PDO('mysql:host=mysql;port=3306', 'root', 'test', [
                \PDO::ATTR_TIMEOUT => 3,
            ]);
            $pdo->query('SELECT 1');

            return $pdo;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function canConnectRedis(): bool
    {
        try {
            $redis = new Redis();
            $redis->connect('redis', 6379, 2);

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 并发 take 不应超额创建连接：冷池上并发冲刺时，工厂的连接建立会
     * 让出协程，检查-再创建之间其他协程同样通过预算检查——预留计数
     * 保证创建中的连接也占预算。
     */
    public function testConcurrentTakeDoesNotExceedMaxConnections(): void
    {
        $created = 0;
        $pool = new SimplePool(
            'test',
            function () use (&$created) {
                $created++;
                \Swoole\Coroutine::sleep(0.01); // 连接建立让出协程

                return new FakeConnection($created);
            },
            new PoolConfig(['max_connections' => 3]),
            new InMemoryEventDispatcher()
        );

        $taken = [];
        \Co\run(function () use ($pool, &$taken) {
            for ($i = 0; $i < 20; $i++) {
                \Swoole\Coroutine::create(function () use ($pool, &$taken) {
                    $connection = $pool->take();
                    $taken[] = $connection;
                    $pool->release($connection);
                });
            }
        });

        self::assertCount(20, $taken, '所有并发 take 均应拿到连接');
        self::assertLessThanOrEqual(3, $created, '并发 take 不应超额创建连接');
    }

    /**
     * 超额连接归还时应被丢弃而不是永久阻塞在满仓 channel 上。
     */
    public function testReleaseDropsOverBudgetConnection(): void
    {
        $pool = new SimplePool(
            'test',
            function () {
                return new FakeConnection(0);
            },
            new PoolConfig(['max_connections' => 2]),
            new InMemoryEventDispatcher()
        );

        $first = $pool->take();
        $second = $pool->take();
        $pool->release($first);
        $pool->release($second);
        // channel 现已满（2/2）
        $this->assertSame(2, $pool->getConnectionsCount());

        // 模拟超额创建的遗留连接（历史竞态产物）：直接注入并归还
        $create = new \ReflectionMethod($pool, 'createConnection');
        $extra = $create->invoke($pool);
        $this->assertSame(3, $pool->getConnectionsCount());

        $coroutineId = (new \ReflectionMethod($pool, 'getCoroutineId'))->invoke($pool);
        $registry = new \ReflectionProperty($pool, 'coroutineConnections');
        $held = $registry->getValue($pool) ?? [];
        $held[$coroutineId][] = $extra;
        $registry->setValue($pool, $held);

        $pool->release($extra->getResource()); // channel 已满：必须立即丢弃而非阻塞

        $this->assertSame(2, $pool->getConnectionsCount(), '超额连接应被移出池');
        $this->assertTrue($extra->getResource()->isClosed(), '超额连接应被关闭');
    }
}

class FakeConnection
{
    private bool $closed = false;

    public function __construct(private readonly int $id)
    {
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }
}
