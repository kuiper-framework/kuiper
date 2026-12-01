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

namespace kuiper\cache\tests;

use kuiper\cache\SimpleCache;
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Ephemeral;
use PHPUnit\Framework\TestCase;

/**
 * PSR-16 适配器 SimpleCache 的公开行为.
 */
class SimpleCacheTest extends TestCase
{
    private CacheItemPool $pool;
    private SimpleCache $cache;

    protected function setUp(): void
    {
        $this->pool = new CacheItemPool(new Ephemeral());
        $this->cache = new SimpleCache($this->pool);
    }

    public function testGetReturnsDefaultWhenKeyIsMissing(): void
    {
        $this->assertNull($this->cache->get('missing'));
        $this->assertSame('fallback', $this->cache->get('missing', 'fallback'));
    }

    public function testSetThenGetReturnsTheValue(): void
    {
        $this->assertTrue($this->cache->set('k', 'v'));

        $this->assertSame('v', $this->cache->get('k'));
        $this->assertSame('v', $this->cache->get('k', 'fallback'));
    }

    public function testSetThenHasReturnsTrue(): void
    {
        $this->cache->set('k', 'v');

        $this->assertTrue($this->cache->has('k'));
        $this->assertFalse($this->cache->has('other'));
    }

    public function testDeleteRemovesTheValue(): void
    {
        $this->cache->set('k', 'v');

        $this->assertTrue($this->cache->delete('k'));
        $this->assertFalse($this->cache->has('k'));
        $this->assertSame('fallback', $this->cache->get('k', 'fallback'));
    }

    public function testClearRemovesEveryValue(): void
    {
        $this->cache->set('a', 1);
        $this->cache->set('b', 2);

        $this->assertTrue($this->cache->clear());

        $this->assertFalse($this->cache->has('a'));
        $this->assertFalse($this->cache->has('b'));
    }

    /**
     * 不传 TTL 时回落到池的默认 TTL（300 秒），条目不会立即过期.
     */
    public function testSetWithoutTtlUsesThePoolDefault(): void
    {
        $this->cache->set('k', 'v');

        $this->assertTrue($this->cache->has('k'));
        $this->assertSame('v', $this->cache->get('k'));
    }

    /**
     * TTL=0 不是「永久」：条目立即失效.
     */
    public function testSetWithZeroTtlExpiresImmediately(): void
    {
        $this->assertTrue($this->cache->set('k', 'v', 0));

        $this->assertFalse($this->cache->has('k'));
        $this->assertSame('fallback', $this->cache->get('k', 'fallback'));
    }

    public function testSetWithTtlKeepsTheValueWhileAlive(): void
    {
        $this->cache->set('k', 'v', 60);

        $this->assertTrue($this->cache->has('k'));
        $this->assertSame('v', $this->cache->get('k'));
    }

    public function testGetMultipleReturnsValuesAndDefaultsForMissingKeys(): void
    {
        $this->cache->set('a', 1);

        $values = $this->cache->getMultiple(['a', 'b']);

        $this->assertSame(['a' => 1, 'b' => null], $values);
    }

    public function testGetMultipleUsesTheGivenDefaultForMissingKeys(): void
    {
        $this->cache->set('a', 1);

        $values = $this->cache->getMultiple(['a', 'b'], 'fallback');

        $this->assertSame(['a' => 1, 'b' => 'fallback'], $values);
    }

    /**
     * PSR-16 的键必须是 string.
     *
     * 原断言固化了 SimpleCache::getMultiple 接受 int 键（转成 string）的
     * 缺陷：同类其他入口（get/set/has/delete）当时直接 TypeError，
     * 键类型契约在同一个类内部都不一致；现统一为拒绝非 string 键.
     */
    public function testGetMultipleRejectsIntegerKeys(): void
    {
        $this->cache->set('1', 'one');

        $this->expectException(\Psr\SimpleCache\InvalidArgumentException::class);
        $this->cache->getMultiple([1]);
    }

    public function testGetMultipleRejectsUnsupportedKeyTypes(): void
    {
        $this->expectException(\Psr\SimpleCache\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cache key must be a non-empty string');

        $this->cache->getMultiple([new \stdClass()]);
    }

    public function testSetMultipleStoresEveryValue(): void
    {
        $this->assertTrue($this->cache->setMultiple(['a' => 1, 'b' => 2]));

        $this->assertSame(1, $this->cache->get('a'));
        $this->assertSame(2, $this->cache->get('b'));
    }

    public function testSetMultipleAcceptsATraversable(): void
    {
        $values = new \ArrayIterator(['a' => 1, 'b' => 2]);

        $this->assertTrue($this->cache->setMultiple($values));

        $this->assertSame(1, $this->cache->get('a'));
        $this->assertSame(2, $this->cache->get('b'));
    }

    public function testSetMultipleAppliesTheGivenTtl(): void
    {
        $this->cache->setMultiple(['a' => 1], 0);

        $this->assertFalse($this->cache->has('a'));
    }

    public function testSetMultipleRejectsUnsupportedValueContainers(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cache values must be array or Traversable');

        $this->cache->setMultiple('not-iterable');
    }

    public function testDeleteMultipleRemovesEveryKey(): void
    {
        $this->cache->set('a', 1);
        $this->cache->set('b', 2);

        $this->assertTrue($this->cache->deleteMultiple(['a', 'b']));

        $this->assertFalse($this->cache->has('a'));
        $this->assertFalse($this->cache->has('b'));
    }

    public function testDeleteMultipleRejectsUnsupportedKeyTypes(): void
    {
        $this->expectException(\Psr\SimpleCache\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cache key must be a non-empty string');

        $this->cache->deleteMultiple([new \stdClass()]);
    }

    /**
     * setMultiple 的键类型错误同样抛 PSR-16 兼容异常（#10）.
     */
    public function testSetMultipleRejectsUnsupportedKeyTypes(): void
    {
        $values = (static function (): \Generator {
            yield 1.5 => 'float-key-value';
        })();

        $this->expectException(\Psr\SimpleCache\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cache key must be a non-empty string');

        $this->cache->setMultiple($values);
    }

    /**
     * 值容器类型错误（非 array / Traversable）也按 PSR-16 规范抛兼容异常.
     */
    public function testSetMultipleRejectsUnsupportedValueTypesWithPsr16Exception(): void
    {
        $this->expectException(\Psr\SimpleCache\InvalidArgumentException::class);

        $this->cache->setMultiple('not-iterable');
    }

    public function testDeleteMultipleWithEmptyListSucceeds(): void
    {
        $this->assertTrue($this->cache->deleteMultiple([]));
    }

    /**
     * PSR-16 要求非法键抛 Psr\SimpleCache\InvalidArgumentException；
     * 池层的键校验异常同时实现了 PSR-16 的标记接口，可以直接透传.
     */
    public function testGetRejectsInvalidKeyWithPsr16Exception(): void
    {
        $this->expectException(\Psr\SimpleCache\InvalidArgumentException::class);

        $this->cache->get('');
    }

    public function testSetRejectsInvalidKeyWithPsr16Exception(): void
    {
        $this->expectException(\Psr\SimpleCache\InvalidArgumentException::class);

        $this->cache->set('//', 'v');
    }

    public function testDeleteRejectsInvalidKeyWithPsr16Exception(): void
    {
        $this->expectException(\Psr\SimpleCache\InvalidArgumentException::class);

        $this->cache->delete('/');
    }

    public function testGetMultipleRejectsInvalidKeyWithPsr16Exception(): void
    {
        $this->expectException(\Psr\SimpleCache\InvalidArgumentException::class);

        $this->cache->getMultiple(['a', '']);
    }
}
