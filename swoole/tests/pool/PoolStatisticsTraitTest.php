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

use kuiper\swoole\coroutine\Channel;
use kuiper\swoole\coroutine\ChannelInterface;
use PHPUnit\Framework\TestCase;

class PoolStatisticsTraitTest extends TestCase
{
    use PoolStatisticsTrait;

    private $channel;
    private $poolConfig;
    private $poolName = 'test-pool';

    protected function setUp(): void
    {
        $this->channel = $this->createMock(ChannelInterface::class);
        $this->poolConfig = new PoolConfig(['max_connections' => 10, 'min_connections' => 1]);
    }

    protected function getChannel(): ChannelInterface
    {
        return $this->channel;
    }

    protected function getPoolConfig(): PoolConfig
    {
        return $this->poolConfig;
    }

    protected function getPoolName(): string
    {
        return $this->poolName;
    }

    public function testGetActiveConnections(): void
    {
        // 初始状态：没有活跃连接
        $this->assertEquals(0, $this->getActiveConnections());

        // 模拟有协程持有连接
        $connection = $this->createMock(ConnectionInterface::class);
        $coroutineId = 1;
        $this->addToCoroutine($coroutineId, $connection);

        $this->assertEquals(1, $this->getActiveConnections());
    }

    public function testGetActiveConnectionsWithMultipleCoroutines(): void
    {
        $connection1 = $this->createMock(ConnectionInterface::class);
        $connection2 = $this->createMock(ConnectionInterface::class);
        $connection3 = $this->createMock(ConnectionInterface::class);

        // 两个协程，一个持有2个连接，一个持有1个
        $this->addToCoroutine(1, $connection1);
        $this->addToCoroutine(1, $connection2);
        $this->addToCoroutine(2, $connection3);

        $this->assertEquals(3, $this->getActiveConnections());
    }

    public function testGetIdleConnections(): void
    {
        $this->channel->expects($this->once())
            ->method('size')
            ->willReturn(5);

        $this->assertEquals(5, $this->getIdleConnections());
    }

    /**
     * 非协程环境的通道（SplQueueChannel / 普通接口实现）pop 不会阻塞，
     * 没有等待协程的概念，恒为 0.
     */
    public function testGetWaitingCoroutinesReturnsZeroForNonCoroutineChannel(): void
    {
        $this->assertEquals(0, $this->getWaitingCoroutines());
    }

    /**
     * Swoole 通道的等待协程数直接透传给统计值.
     */
    public function testGetWaitingCoroutinesDelegatesToTheChannel(): void
    {
        $this->channel = new class extends Channel {
            public function __construct()
            {
            }

            public function waitingConsumers(): int
            {
                return 7;
            }
        };

        $this->assertSame(7, $this->getWaitingCoroutines());
    }

    /**
     * getStatistics() 必须暴露 waiting_coroutines 键（Prometheus 导出器读取它）.
     */
    public function testGetStatisticsContainsWaitingCoroutines(): void
    {
        $this->channel->method('size')->willReturn(3);

        $stats = $this->getStatistics();

        $this->assertArrayHasKey('waiting_coroutines', $stats);
        $this->assertSame(0, $stats['waiting_coroutines']);
    }

    public function testGetTotalCreated(): void
    {
        // 初始状态
        $this->assertEquals(0, $this->getTotalCreated());

        // 记录创建连接
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('getId')->willReturn(1);
        $this->recordConnectionCreate($connection);

        $this->assertEquals(1, $this->getTotalCreated());

        // 再创建一个
        $connection2 = $this->createMock(ConnectionInterface::class);
        $connection2->method('getId')->willReturn(2);
        $this->recordConnectionCreate($connection2);

        $this->assertEquals(2, $this->getTotalCreated());
    }

    public function testGetTotalDestroyed(): void
    {
        // 初始状态
        $this->assertEquals(0, $this->getTotalDestroyed());

        // 创建连接
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('getId')->willReturn(1);
        $this->recordConnectionCreate($connection);

        // 销毁连接
        $this->recordConnectionDestroy($connection);

        $this->assertEquals(1, $this->getTotalDestroyed());
    }

    public function testGetAverageWaitTime(): void
    {
        // 初始状态：无等待记录
        $this->assertEquals(0.0, $this->getAverageWaitTime());

        // 记录一次等待
        $this->recordWaitTime(0.1);

        $this->assertEquals(0.1, $this->getAverageWaitTime());

        // 再记录一次等待
        $this->recordWaitTime(0.2);

        $expectedAverage = (0.1 + 0.2) / 2;
        $this->assertEquals($expectedAverage, $this->getAverageWaitTime());
    }

    public function testGetAverageWaitTimeWithNoWaits(): void
    {
        // 没有等待记录时应该返回 0.0
        $this->assertEquals(0.0, $this->getAverageWaitTime());
    }

    public function testGetAverageWaitTimeWithMultipleWaits(): void
    {
        $waitTimes = [0.05, 0.1, 0.15, 0.2];
        foreach ($waitTimes as $time) {
            $this->recordWaitTime($time);
        }

        $expected = array_sum($waitTimes) / count($waitTimes);
        $this->assertEquals($expected, $this->getAverageWaitTime());
    }

    public function testGetStatistics(): void
    {
        $this->channel->method('size')->willReturn(3);

        // 创建一些连接
        for ($i = 1; $i <= 5; ++$i) {
            $connection = $this->createMock(ConnectionInterface::class);
            $connection->method('getId')->willReturn($i);
            $this->recordConnectionCreate($connection);
        }

        // 销毁一个连接
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('getId')->willReturn(1);
        $this->recordConnectionDestroy($connection);

        // 记录等待时间
        $this->recordWaitTime(0.1);
        $this->recordWaitTime(0.2);

        $stats = $this->getStatistics();

        $this->assertIsArray($stats);
        $this->assertEquals('test-pool', $stats['pool_name']);
        $this->assertEquals(0, $stats['active_connections']); // 没有协程持有连接
        $this->assertEquals(3, $stats['idle_connections']);
        $this->assertEquals(4, $stats['total_connections']); // 5创建 - 1销毁 = 4
        $this->assertEquals(5, $stats['total_created']);
        $this->assertEquals(1, $stats['total_destroyed']);
        $this->assertEqualsWithDelta(0.15, $stats['average_wait_time'], 0.0001); // (0.1 + 0.2) / 2
        $this->assertEquals(2, $stats['wait_count']);
        $this->assertEquals(10, $stats['max_connections']);
        $this->assertEquals(1, $stats['min_connections']);
    }

    public function testRecordWaitTime(): void
    {
        $this->assertEquals(0, $this->getWaitCount());

        $this->recordWaitTime(0.5);

        // 通过反射访问私有属性验证
        $this->assertEquals(1, $this->getWaitCount());
    }

    public function testRecordConnectionCreate(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('getId')->willReturn(100);

        $this->recordConnectionCreate($connection);

        $connections = $this->getConnectionsArray();
        $this->assertArrayHasKey(100, $connections);
        $this->assertSame($connection, $connections[100]);
    }

    public function testRecordConnectionDestroy(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('getId')->willReturn(200);

        // 先创建
        $this->recordConnectionCreate($connection);
        $this->assertArrayHasKey(200, $this->getConnectionsArray());

        // 再销毁
        $this->recordConnectionDestroy($connection);
        $this->assertArrayNotHasKey(200, $this->getConnectionsArray());
    }

    public function testGetConnectionsArray(): void
    {
        $connection1 = $this->createMock(ConnectionInterface::class);
        $connection1->method('getId')->willReturn(1);

        $connection2 = $this->createMock(ConnectionInterface::class);
        $connection2->method('getId')->willReturn(2);

        $this->recordConnectionCreate($connection1);
        $this->recordConnectionCreate($connection2);

        $connections = $this->getConnectionsArray();

        $this->assertIsArray($connections);
        $this->assertCount(2, $connections);
        $this->assertArrayHasKey(1, $connections);
        $this->assertArrayHasKey(2, $connections);
    }

    public function testAddAndRemoveFromCoroutine(): void
    {
        // 原实现暴露整份拷贝的 getter/setter 对，破坏 trait 内部状态不变量；
        // 改为语义化操作后直接测试增删行为
        $connection = $this->createMock(ConnectionInterface::class);
        $resource = new \stdClass();
        $connection->method('getResource')->willReturn($resource);

        $this->addToCoroutine(1, $connection);
        $this->assertTrue($this->hasCoroutineConnections(1));

        $this->assertSame($connection, $this->removeFromCoroutine(1, $resource));
        $this->assertFalse($this->hasCoroutineConnections(1));
        $this->assertNull($this->removeFromCoroutine(1, $resource));
    }

    public function testTakeCoroutineConnectionsClearsTheEntry(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);

        $this->addToCoroutine(2, $connection);
        $taken = $this->takeCoroutineConnections(2);

        $this->assertSame([$connection], $taken);
        $this->assertFalse($this->hasCoroutineConnections(2));
    }

    public function testClearConnections(): void
    {
        // 创建一些连接
        for ($i = 1; $i <= 3; ++$i) {
            $connection = $this->createMock(ConnectionInterface::class);
            $connection->method('getId')->willReturn($i);
            $this->recordConnectionCreate($connection);
        }

        $this->assertCount(3, $this->getConnectionsArray());

        // 清空连接
        $this->clearConnections();

        $this->assertCount(0, $this->getConnectionsArray());
    }

    public function testStatisticsWithActiveConnections(): void
    {
        $this->channel->method('size')->willReturn(2);

        // 模拟有活跃连接
        $connection1 = $this->createMock(ConnectionInterface::class);
        $connection2 = $this->createMock(ConnectionInterface::class);

        $this->addToCoroutine(1, $connection1);
        $this->addToCoroutine(2, $connection2);

        $stats = $this->getStatistics();

        $this->assertEquals(2, $stats['active_connections']);
        $this->assertEquals(2, $stats['idle_connections']);
    }

    // 辅助方法：通过反射访问受保护的属性进行验证
    private function getWaitCount(): int
    {
        $reflection = new \ReflectionClass($this);
        $property = $reflection->getProperty('waitCount');
        $property->setAccessible(true);

        return $property->getValue($this);
    }
}
