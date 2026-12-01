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

namespace kuiper\swoole\coroutine;

use PHPUnit\Framework\TestCase;

class SplQueueChannelTest extends TestCase
{
    private SplQueueChannel $channel;

    protected function setUp(): void
    {
        $this->channel = new SplQueueChannel();
    }

    public function testPushAndPop(): void
    {
        $data = 'test-data';

        $result = $this->channel->push($data);
        $this->assertTrue($result);

        $popped = $this->channel->pop();
        $this->assertEquals($data, $popped);
    }

    public function testPopFromEmptyQueue(): void
    {
        $result = $this->channel->pop();

        $this->assertFalse($result);
    }

    public function testPopWithTimeoutWaitsBeforeFailingOnEmptyQueue(): void
    {
        // 原实现立即返回 false，导致连接池配置的 waitTimeout 被绕过
        $start = microtime(true);
        $result = $this->channel->pop(0.1);
        $elapsed = microtime(true) - $start;

        $this->assertFalse($result);
        $this->assertGreaterThanOrEqual(0.1, $elapsed);
    }

    public function testPopWithTimeoutReturnsItemOnceAvailable(): void
    {
        $this->channel->push('delayed');

        $this->assertSame('delayed', $this->channel->pop(0.1));
    }

    public function testSize(): void
    {
        $this->assertEquals(0, $this->channel->size());

        $this->channel->push('item1');
        $this->assertEquals(1, $this->channel->size());

        $this->channel->push('item2');
        $this->assertEquals(2, $this->channel->size());

        $this->channel->pop();
        $this->assertEquals(1, $this->channel->size());
    }

    public function testPushMultipleItems(): void
    {
        $items = ['item1', 'item2', 'item3'];

        foreach ($items as $item) {
            $this->channel->push($item);
        }

        $this->assertEquals(count($items), $this->channel->size());
    }

    public function testPopMultipleItems(): void
    {
        $items = ['item1', 'item2', 'item3'];

        foreach ($items as $item) {
            $this->channel->push($item);
        }

        foreach ($items as $expected) {
            $actual = $this->channel->pop();
            $this->assertEquals($expected, $actual);
        }

        $this->assertEquals(0, $this->channel->size());
    }

    public function testPushWithDataTypes(): void
    {
        // 字符串
        $this->channel->push('string');
        $this->assertEquals('string', $this->channel->pop());

        // 数组
        $array = ['key' => 'value'];
        $this->channel->push($array);
        $this->assertEquals($array, $this->channel->pop());

        // 对象
        $object = (object) ['property' => 'value'];
        $this->channel->push($object);
        $this->assertEquals($object, $this->channel->pop());

        // 数字
        $this->channel->push(123);
        $this->assertEquals(123, $this->channel->pop());

        // 布尔值
        $this->channel->push(true);
        $this->assertTrue($this->channel->pop());

        // null
        $this->channel->push(null);
        $this->assertNull($this->channel->pop());
    }

    public function testSizeAfterPushAndPop(): void
    {
        $this->assertEquals(0, $this->channel->size());

        $this->channel->push('item1');
        $this->assertEquals(1, $this->channel->size());

        $this->channel->push('item2');
        $this->assertEquals(2, $this->channel->size());

        $this->channel->pop();
        $this->assertEquals(1, $this->channel->size());

        $this->channel->pop();
        $this->assertEquals(0, $this->channel->size());
    }

    public function testFifoOrder(): void
    {
        $items = ['first', 'second', 'third'];

        foreach ($items as $item) {
            $this->channel->push($item);
        }

        // FIFO: 先进先出
        $this->assertEquals('first', $this->channel->pop());
        $this->assertEquals('second', $this->channel->pop());
        $this->assertEquals('third', $this->channel->pop());
    }

    public function testPushIgnoresTimeout(): void
    {
        // SplQueueChannel 的 push 方法忽略 timeout 参数
        $result = $this->channel->push('data', 1.5);

        $this->assertTrue($result);
        $this->assertEquals('data', $this->channel->pop());
    }

    public function testPopIgnoresTimeout(): void
    {
        $this->channel->push('data');

        // SplQueueChannel 的 pop 方法忽略 timeout 参数
        $result = $this->channel->pop(0.5);

        $this->assertEquals('data', $result);
    }

    public function testPopWithTimeoutOnEmptyQueue(): void
    {
        // 即使指定了 timeout，空队列也应该返回 false
        $result = $this->channel->pop(1.0);

        $this->assertFalse($result);
    }

    public function testPushReturnsTrue(): void
    {
        // SplQueueChannel 的 push 方法总是返回 true
        $result = $this->channel->push('any-data');

        $this->assertTrue($result);
    }

    public function testComplexDataStructure(): void
    {
        $complexData = [
            'users' => [
                ['name' => 'Alice', 'age' => 30],
                ['name' => 'Bob', 'age' => 25],
            ],
            'metadata' => [
                'count' => 2,
                'timestamp' => time(),
            ],
        ];

        $this->channel->push($complexData);
        $result = $this->channel->pop();

        $this->assertEquals($complexData, $result);
        $this->assertCount(2, $result['users']);
        $this->assertEquals('Alice', $result['users'][0]['name']);
    }

    public function testBinaryData(): void
    {
        // 二进制数据
        $binaryData = random_bytes(32);

        $this->channel->push($binaryData);
        $result = $this->channel->pop();

        $this->assertEquals($binaryData, $result);
    }

    public function testLargeDataSet(): void
    {
        $largeData = range(1, 1000);

        foreach ($largeData as $item) {
            $this->channel->push($item);
        }

        $this->assertEquals(1000, $this->channel->size());

        foreach ($largeData as $expected) {
            $actual = $this->channel->pop();
            $this->assertEquals($expected, $actual);
        }

        $this->assertEquals(0, $this->channel->size());
    }

    public function testInterleavedPushAndPop(): void
    {
        $this->channel->push('a');
        $this->channel->push('b');

        $this->assertEquals('a', $this->channel->pop());

        $this->channel->push('c');

        $this->assertEquals('b', $this->channel->pop());
        $this->assertEquals('c', $this->channel->pop());
        $this->assertFalse($this->channel->pop());
    }

    public function testMultipleChannels(): void
    {
        $channel1 = new SplQueueChannel();
        $channel2 = new SplQueueChannel();

        $channel1->push('channel1-data');
        $channel2->push('channel2-data');

        $this->assertEquals('channel1-data', $channel1->pop());
        $this->assertEquals('channel2-data', $channel2->pop());

        // 验证通道之间独立
        $this->assertEquals(0, $channel1->size());
        $this->assertEquals(0, $channel2->size());
    }
}
