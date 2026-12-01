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

namespace kuiper\cache;

use kuiper\cache\SwooleTableCache;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('swoole')]
class SwooleTableCacheTest extends TestCase
{
    public function testSetAndGet(): void
    {
        $cache = new SwooleTableCache();

        $cache->set('key1', 'value1');
        $this->assertEquals('value1', $cache->get('key1'));

        $cache->set('key2', ['array' => 'value']);
        $this->assertEquals(['array' => 'value'], $cache->get('key2'));
    }

    public function testGetNonExistentKey(): void
    {
        $cache = new SwooleTableCache();

        $this->assertNull($cache->get('nonexistent'));
        $this->assertEquals('default', $cache->get('nonexistent', 'default'));
    }

    public function testDelete(): void
    {
        $cache = new SwooleTableCache();

        $cache->set('key', 'value');
        $this->assertEquals('value', $cache->get('key'));

        $cache->delete('key');
        $this->assertNull($cache->get('key'));
    }

    public function testClear(): void
    {
        $cache = new SwooleTableCache(60, 100);

        // 添加多个条目
        for ($i = 0; $i < 50; $i++) {
            $cache->set("key{$i}", "value{$i}");
        }

        // 验证条目存在
        $this->assertEquals('value10', $cache->get('key10'));

        // 清空缓存
        $cache->clear();

        // 验证所有条目已删除
        $this->assertNull($cache->get('key10'));
        $this->assertNull($cache->get('key0'));
        $this->assertNull($cache->get('key49'));
    }

    public function testClearPerformance(): void
    {
        $cache = new SwooleTableCache(60, 10000);

        // 填充缓存
        for ($i = 0; $i < 1000; $i++) {
            $cache->set("key{$i}", "value{$i}");
        }

        $start = microtime(true);
        $cache->clear();
        $duration = microtime(true) - $start;

        // 新的 clear() 实现应该非常快 (< 10ms)
        $this->assertLessThan(0.01, $duration, 'clear() should be very fast with table recreation');
    }

    public function testSetMultipleAndGetMultiple(): void
    {
        $cache = new SwooleTableCache();

        $values = [
            'key1' => 'value1',
            'key2' => 'value2',
            'key3' => 'value3',
        ];

        $cache->setMultiple($values);

        $result = $cache->getMultiple(['key1', 'key2', 'key3']);

        $this->assertEquals($values, $result);
    }

    public function testDeleteMultiple(): void
    {
        $cache = new SwooleTableCache();

        $cache->setMultiple([
            'key1' => 'value1',
            'key2' => 'value2',
            'key3' => 'value3',
        ]);

        $cache->deleteMultiple(['key1', 'key3']);

        $this->assertNull($cache->get('key1'));
        $this->assertEquals('value2', $cache->get('key2'));
        $this->assertNull($cache->get('key3'));
    }

    /**
     * setMultiple 必须传播失败：超长序列化被 set() 拒绝时不能恒 true.
     */
    public function testSetMultiplePropagatesFailure(): void
    {
        // dataSize(size) 足够放一条正常值；超大条目触发 set() 返回 false
        $cache = new SwooleTableCache(60, 100, 100);

        $this->assertTrue($cache->set('ok', 'fine'));
        $this->assertFalse($cache->set('too-large', str_repeat('x', 200)));

        $this->assertFalse($cache->setMultiple([
            'ok2' => 'fine',
            'too-large2' => str_repeat('x', 200),
        ]));
    }

    public function testHas(): void
    {
        $cache = new SwooleTableCache();

        $cache->set('key', 'value');

        $this->assertTrue($cache->has('key'));
        $this->assertFalse($cache->has('nonexistent'));
    }

    public function testExpiry(): void
    {
        // 使用很短的 TTL
        $cache = new SwooleTableCache(1); // 1 秒过期

        $cache->set('key', 'value');

        // 立即获取应该成功
        $this->assertEquals('value', $cache->get('key'));

        // 等待过期
        sleep(2);

        // 过期后应该返回 null
        $this->assertNull($cache->get('key'));
    }

    public function testCustomTtl(): void
    {
        $cache = new SwooleTableCache(60); // 默认 60 秒

        $cache->set('key', 'value', 1); // 覆盖为 1 秒

        // 立即获取应该成功
        $this->assertEquals('value', $cache->get('key'));

        // 等待过期
        sleep(2);

        // 过期后应该返回 null
        $this->assertNull($cache->get('key'));
    }

    public function testUnserializeSafety(): void
    {
        $cache = new SwooleTableCache();

        // 测试只能反序列化基本类型和数组
        $cache->set('array', ['key' => 'value']);
        $this->assertEquals(['key' => 'value'], $cache->get('array'));

        $cache->set('string', 'test');
        $this->assertEquals('test', $cache->get('string'));

        $cache->set('number', 123);
        $this->assertEquals(123, $cache->get('number'));

        $cache->set('float', 1.23);
        $this->assertEquals(1.23, $cache->get('float'));
    }

    public function testTableCapacity(): void
    {
        $capacity = 100;
        $cache = new SwooleTableCache(60, $capacity);

        // 填充到容量上限
        for ($i = 0; $i < $capacity; $i++) {
            $cache->set("key{$i}", "value{$i}");
        }

        // 所有条目都应该可访问
        $this->assertEquals('value50', $cache->get('key50'));

        // 超过容量的条目可能被覆盖或拒绝(取决于 Swoole Table 实现)
        // 这里只验证容量内的条目正常
    }

    public function testClearAndRefill(): void
    {
        $cache = new SwooleTableCache(60, 100);

        // 第一次填充
        for ($i = 0; $i < 50; $i++) {
            $cache->set("key{$i}", "value{$i}");
        }

        // 清空
        $cache->clear();

        // 第二次填充
        for ($i = 0; $i < 50; $i++) {
            $cache->set("key2_{$i}", "value2_{$i}");
        }

        // 新条目应该正常工作
        $this->assertEquals('value2_25', $cache->get('key2_25'));

        // 旧条目不应该存在
        $this->assertNull($cache->get('key25'));
    }
}
