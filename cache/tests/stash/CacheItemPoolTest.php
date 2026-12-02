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

namespace kuiper\cache\tests\stash;

use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Ephemeral;
use kuiper\cache\support\RecordingDriver;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;

/**
 * CacheItemPool 的 TTL 语义与批量操作.
 */
class CacheItemPoolTest extends TestCase
{
    private RecordingDriver $driver;
    private CacheItemPool $pool;

    protected function setUp(): void
    {
        $this->driver = new RecordingDriver();
        $this->pool = new CacheItemPool($this->driver);
    }

    public function testDefaultTtlIs300Seconds(): void
    {
        $this->assertSame(300, $this->pool->getDefaultTtl());
    }

    public function testSetDefaultTtlChangesThePoolDefault(): void
    {
        $this->pool->setDefaultTtl(60);

        $this->assertSame(60, $this->pool->getDefaultTtl());
    }

    /**
     * CacheItem::set() 只改内存值，不改写命中状态（与 symfony/cache 一致）：
     * 命中状态只反映驱动里的内容，未落盘的值不应表现为「命中」。
     */
    public function testSetDoesNotMarkTheItemAsHit(): void
    {
        $item = $this->pool->getItem('k');
        $this->assertFalse($item->isHit());

        $item->set('v');

        $this->assertFalse($item->isHit(), 'set() 不得把条目变成命中');
        $this->assertSame('v', $item->get(), 'get() 返回刚设置的值');

        $this->pool->save($item);

        $this->assertTrue($this->pool->getItem('k')->isHit(), '落盘后重新取条目才是命中');
    }

    public function testItemInheritsThePoolDefaultTtl(): void
    {
        $item = $this->pool->getItem('k');
        $item->set('v');
        $this->pool->save($item);

        $expiration = $this->driver->expirationOf('k');
        $this->assertNotNull($expiration);
        $this->assertGreaterThanOrEqual(time() + 299, $expiration);
        $this->assertLessThanOrEqual(time() + 301, $expiration);
    }

    public function testItemInheritsTheCustomPoolDefaultTtl(): void
    {
        $this->pool->setDefaultTtl(60);

        $item = $this->pool->getItem('k');
        $item->set('v');
        $this->pool->save($item);

        $expiration = $this->driver->expirationOf('k');
        $this->assertNotNull($expiration);
        $this->assertGreaterThanOrEqual(time() + 59, $expiration);
        $this->assertLessThanOrEqual(time() + 61, $expiration);
    }

    public function testExplicitExpiresAfterOverridesThePoolDefault(): void
    {
        $item = $this->pool->getItem('k');
        $item->set('v');
        $item->expiresAfter(10);
        $this->pool->save($item);

        $expiration = $this->driver->expirationOf('k');
        $this->assertNotNull($expiration);
        $this->assertGreaterThanOrEqual(time() + 9, $expiration);
        $this->assertLessThanOrEqual(time() + 11, $expiration);
    }

    /**
     * PSR-6 语义：expiresAfter(null) 表示条目永不过期.
     *
     * 原断言固化了 expiresAfter(null) 回落 DEFAULT_TTL（300 秒）的缺陷：
     * PSR-6 规定 null 应存为不过期，且默认 TTL 已由 setDefaultTtl 在
     * getItem() 时注入，save() 再兜底一套常量会与池的默认值互相矛盾.
     */
    public function testExpiresAfterNullStoresForever(): void
    {
        $this->pool->setDefaultTtl(60);

        $item = $this->pool->getItem('k');
        $item->set('v');
        $item->expiresAfter(null);
        $this->pool->save($item);

        $expiration = $this->driver->expirationOf('k');
        $this->assertNotNull($expiration);
        $this->assertSame(PHP_INT_MAX, $expiration);
    }

    /**
     * TTL=0 也不是「永久」：到期时间就是当下，读取时立刻失效.
     */
    public function testExpiresAfterZeroExpiresImmediately(): void
    {
        $pool = new CacheItemPool(new Ephemeral());

        $item = $pool->getItem('k');
        $item->set('v');
        $item->expiresAfter(0);
        $pool->save($item);

        $this->assertFalse($pool->hasItem('k'));
        $this->assertNull($pool->getItem('k')->get());
    }

    public function testExpiresAfterNegativeTtlThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('TTL cannot be negative');

        $this->pool->getItem('k')->expiresAfter(-1);
    }

    public function testExpiresAfterDateIntervalIsSupported(): void
    {
        $item = $this->pool->getItem('k');
        $item->set('v');
        $item->expiresAfter(new \DateInterval('PT30S'));
        $this->pool->save($item);

        $expiration = $this->driver->expirationOf('k');
        $this->assertNotNull($expiration);
        $this->assertGreaterThanOrEqual(time() + 29, $expiration);
        $this->assertLessThanOrEqual(time() + 31, $expiration);
    }

    public function testGetItemsReturnsOneItemPerRequestedKey(): void
    {
        $items = $this->pool->getItems(['a', 'b']);

        $this->assertCount(2, $items);
        $this->assertSame(['a', 'b'], array_keys(iterator_to_array($items)));
    }

    public function testGetItemsReturnsEmptyIteratorWhenNoKeyGiven(): void
    {
        $items = $this->pool->getItems();

        $this->assertCount(0, $items);
    }

    public function testSaveDeferredDoesNotWriteBeforeCommit(): void
    {
        $item = $this->pool->getItem('k');
        $item->set('v');

        $this->assertTrue($this->pool->saveDeferred($item));
        $this->assertArrayNotHasKey('k', $this->driver->stored);
    }

    public function testCommitPersistsDeferredItems(): void
    {
        $item = $this->pool->getItem('k');
        $item->set('v');
        $this->pool->saveDeferred($item);

        $this->assertTrue($this->pool->commit());
        $this->assertArrayHasKey('k', $this->driver->stored);
    }

    public function testCommitWithoutDeferredItemsSucceeds(): void
    {
        $this->assertTrue($this->pool->commit());
        $this->assertSame([], $this->driver->stored);
    }

    public function testCommitClearsDeferredItemsSoSecondCommitIsNoop(): void
    {
        $item = $this->pool->getItem('k');
        $item->set('v');
        $this->pool->saveDeferred($item);
        $this->pool->commit();

        $this->driver->stored = [];
        $this->assertTrue($this->pool->commit());
        $this->assertSame([], $this->driver->stored);
    }

    public function testDeleteItemRemovesTheValue(): void
    {
        $pool = new CacheItemPool(new Ephemeral());
        $item = $pool->getItem('k');
        $item->set('v');
        $pool->save($item);

        $this->assertTrue($pool->deleteItem('k'));
        $this->assertFalse($pool->hasItem('k'));
    }

    public function testDeleteItemsDeletesEveryKey(): void
    {
        $item = $this->pool->getItem('a');
        $item->set('v');
        $this->pool->save($item);
        $item = $this->pool->getItem('b');
        $item->set('v');
        $this->pool->save($item);

        $this->assertTrue($this->pool->deleteItems(['a', 'b']));
        // 原断言固化了 deleteItem(s) 走 clear($key) 的缺陷：clear 是键树语义，
        // 同一驱动的 clear('a') 会把 'ab'/'ac' 等兄弟键一并删除
        $this->assertSame(['a', 'b'], $this->driver->deleted);
        $this->assertSame([], $this->driver->cleared);
    }

    public function testDeleteItemsWithEmptyListSucceeds(): void
    {
        $this->assertTrue($this->pool->deleteItems([]));
        $this->assertSame([], $this->driver->cleared);
    }

    public function testClearEmptiesTheWholePool(): void
    {
        $pool = new CacheItemPool(new Ephemeral());
        $item = $pool->getItem('k');
        $item->set('v');
        $pool->save($item);

        $this->assertTrue($pool->clear());
        $this->assertFalse($pool->hasItem('k'));
    }

    public function testHasItemReflectsExistence(): void
    {
        $pool = new CacheItemPool(new Ephemeral());

        $this->assertFalse($pool->hasItem('k'));

        $item = $pool->getItem('k');
        $item->set('v');
        $pool->save($item);

        $this->assertTrue($pool->hasItem('k'));
    }

    public function testSaveRejectsForeignCacheItemImplementation(): void
    {
        $foreign = new class implements CacheItemInterface {
            public function getKey(): string
            {
                return 'foreign';
            }

            public function get(): mixed
            {
                return null;
            }

            public function isHit(): bool
            {
                return false;
            }

            public function set(mixed $value): static
            {
                return $this;
            }

            public function expiresAt(?\DateTimeInterface $expiration): static
            {
                return $this;
            }

            public function expiresAfter(\DateInterval|int|null $time): static
            {
                return $this;
            }
        };

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported cache item implementation');
        $this->pool->save($foreign);
    }

    public function testItemClassCanBeReplaced(): void
    {
        $this->assertSame(\kuiper\cache\stash\CacheItem::class, $this->pool->getItemClass());

        $this->pool->setItemClass(\kuiper\cache\stash\CacheItem::class);
        $this->assertSame(\kuiper\cache\stash\CacheItem::class, $this->pool->getItemClass());
    }

    /**
     * PSR-6：键非法时 getItem 必须抛 Psr\Cache\InvalidArgumentException.
     *
     * 规则与驱动层一致（见 KeyValidator）：空键、只含分隔符的键都非法.
     */
    public function testGetItemRejectsInvalidKeys(): void
    {
        foreach (['', '/', '//'] as $key) {
            try {
                $this->pool->getItem($key);
                $this->fail(sprintf('getItem(%s) 应当抛出异常', var_export($key, true)));
            } catch (\Psr\Cache\InvalidArgumentException $e) {
                $this->assertStringContainsString('must contain at least one non-empty segment', $e->getMessage());
            }
        }
    }

    public function testGetItemAcceptsKeysWithEmptySegmentsButAValidOne(): void
    {
        // 'a//' 有有效分段 'a'，属于合法键
        $this->assertInstanceOf(CacheItemInterface::class, $this->pool->getItem('a//'));
    }

    public function testGetItemsRejectsInvalidKeysWithoutReturningPartialResults(): void
    {
        $this->expectException(\Psr\Cache\InvalidArgumentException::class);

        $this->pool->getItems(['good', '']);
    }

    public function testGetItemsWithValidKeysReturnsItemsForEveryKey(): void
    {
        $items = $this->pool->getItems(['a', 'b/c']);

        $this->assertSame(['a', 'b/c'], array_keys(iterator_to_array($items)));
    }

    public function testHasItemRejectsInvalidKeys(): void
    {
        $this->expectException(\Psr\Cache\InvalidArgumentException::class);

        $this->pool->hasItem('/');
    }

    public function testDeleteItemRejectsInvalidKeys(): void
    {
        $this->expectException(\Psr\Cache\InvalidArgumentException::class);

        $this->pool->deleteItem('');
    }

    public function testDeleteItemsRejectsInvalidKeysWithoutDeletingAnything(): void
    {
        $item = $this->pool->getItem('kept');
        $item->set('v');
        $this->pool->save($item);

        try {
            $this->pool->deleteItems(['kept', '//']);
            $this->fail('deleteItems 应当抛出异常');
        } catch (\Psr\Cache\InvalidArgumentException $e) {
            $this->assertStringContainsString('must contain at least one non-empty segment', $e->getMessage());
        }

        // 先校验后删除：合法的键不能被顺手删掉
        $this->assertTrue($this->pool->hasItem('kept'));
    }

    public function testInvalidKeyExceptionAlsoSatisfiesPsr16Interface(): void
    {
        try {
            $this->pool->getItem('');
            $this->fail('getItem 应当抛出异常');
        } catch (\Psr\SimpleCache\InvalidArgumentException $e) {
            // SimpleCache 适配层会把池层异常透传给 PSR-16 调用方，
            // 异常必须同时满足 PSR-16 的标记接口
            $this->assertStringContainsString('must contain at least one non-empty segment', $e->getMessage());
        }
    }
}
