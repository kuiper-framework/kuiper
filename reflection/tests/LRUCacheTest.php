<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\cache\LRUCache;
use PHPUnit\Framework\TestCase;

class LRUCacheTest extends TestCase
{
    public function testSetAndGet(): void
    {
        $cache = new LRUCache(10);
        $cache->set('key1', 'value1');

        $this->assertEquals('value1', $cache->get('key1'));
    }

    public function testGetNonExistentKey(): void
    {
        $cache = new LRUCache(10);

        $this->assertNull($cache->get('nonexistent'));
    }

    public function testHas(): void
    {
        $cache = new LRUCache(10);
        $cache->set('key1', 'value1');

        $this->assertTrue($cache->has('key1'));
        $this->assertFalse($cache->has('nonexistent'));
    }

    public function testUpdateExistingKey(): void
    {
        $cache = new LRUCache(10);
        $cache->set('key1', 'value1');
        $cache->set('key1', 'value2');

        $this->assertEquals('value2', $cache->get('key1'));
        $this->assertEquals(1, $cache->getSize());
    }

    public function testEvictionWhenFull(): void
    {
        $cache = new LRUCache(5);

        // 填满缓存
        for ($i = 1; $i <= 5; ++$i) {
            $cache->set('key'.$i, 'value'.$i);
        }

        $this->assertEquals(5, $cache->getSize());

        // 添加第6个元素,应该触发淘汰
        $cache->set('key6', 'value6');

        // 缓存大小应该减少(淘汰了部分条目)
        $this->assertLessThan(6, $cache->getSize());
        $this->assertEquals('value6', $cache->get('key6'));
    }

    public function testLRUEvictionOrder(): void
    {
        $cache = new LRUCache(3);

        $cache->set('key1', 'value1');
        $cache->set('key2', 'value2');
        $cache->set('key3', 'value3');

        // 访问 key1,使其成为最近使用
        $cache->get('key1');

        // 添加新元素,应该淘汰 key2(最少使用)
        $cache->set('key4', 'value4');

        $this->assertEquals('value1', $cache->get('key1')); // 仍然存在
        $this->assertNull($cache->get('key2')); // 被淘汰
        $this->assertEquals('value3', $cache->get('key3')); // 仍然存在
        $this->assertEquals('value4', $cache->get('key4')); // 新添加的
    }

    public function testClear(): void
    {
        $cache = new LRUCache(10);
        $cache->set('key1', 'value1');
        $cache->set('key2', 'value2');

        $cache->clear();

        $this->assertEquals(0, $cache->getSize());
        $this->assertFalse($cache->has('key1'));
        $this->assertFalse($cache->has('key2'));
    }

    public function testGetMaxSize(): void
    {
        $cache = new LRUCache(100);

        $this->assertEquals(100, $cache->getMaxSize());
    }

    public function testInvalidMaxSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new LRUCache(0);
    }

    public function testInvalidEvictionRatio(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new LRUCache(10, 1.5); // 淘汰比例不能 >= 1
    }

    public function testComplexEvictionScenario(): void
    {
        $cache = new LRUCache(10, 0.2); // 每次淘汰 20%

        // 填满缓存
        for ($i = 1; $i <= 10; ++$i) {
            $cache->set('key'.$i, 'value'.$i);
        }

        $this->assertEquals(10, $cache->getSize());

        // 添加新元素,触发淘汰(应该淘汰 2 个,即 20%)
        $cache->set('key11', 'value11');

        $this->assertLessThanOrEqual(9, $cache->getSize());
        $this->assertEquals('value11', $cache->get('key11'));
    }

    public function testAccessUpdatesTimestamp(): void
    {
        $cache = new LRUCache(3);

        $cache->set('key1', 'value1');
        $cache->set('key2', 'value2');
        $cache->set('key3', 'value3');

        // 多次访问 key2
        $cache->get('key2');
        $cache->get('key2');

        // 添加新元素,应该淘汰 key1 或 key3,而不是 key2
        $cache->set('key4', 'value4');

        $this->assertEquals('value2', $cache->get('key2'));
    }

    public function testNullValue(): void
    {
        $cache = new LRUCache(10);

        $cache->set('key1', null);

        $this->assertTrue($cache->has('key1'));
        $this->assertNull($cache->get('key1'));
    }

    public function testMixedValueTypes(): void
    {
        $cache = new LRUCache(10);

        $cache->set('string', 'value');
        $cache->set('int', 123);
        $cache->set('array', ['a', 'b']);
        $cache->set('object', new \stdClass());
        $cache->set('bool', true);

        $this->assertEquals('value', $cache->get('string'));
        $this->assertEquals(123, $cache->get('int'));
        $this->assertEquals(['a', 'b'], $cache->get('array'));
        $this->assertInstanceOf(\stdClass::class, $cache->get('object'));
        $this->assertTrue($cache->get('bool'));
    }
}
