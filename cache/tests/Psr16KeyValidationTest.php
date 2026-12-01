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

use kuiper\cache\stash\InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * PSR-16 直接实现（不经 stash 池）的键校验行为.
 *
 * 校验规则与池层一致（{@see \kuiper\cache\stash\KeyValidator}）：
 * 键必须至少包含一个非空分段；异常同时实现 PSR-6 / PSR-16 的
 * InvalidArgumentException 标记接口，按各自规范捕获均可。
 * 批量方法先整体校验再执行，任何一个键非法时不做部分生效.
 */
class Psr16KeyValidationTest extends TestCase
{
    public static function invalidKeys(): array
    {
        return [
            'empty key' => [''],
            'slash only' => ['/'],
            'empty segments' => ['//'],
        ];
    }

    private function createCaches(): array
    {
        $caches = [new ArrayCache()];
        if (extension_loaded('swoole')) {
            $caches[] = new SwooleTableCache();
        }
        $caches[] = new ChainedCache([new ArrayCache()]);
        if (extension_loaded('swoole')) {
            $caches[] = new ChainedCache([new SwooleTableCache()]);
        }

        return $caches;
    }

    /**
     * @dataProvider invalidKeys
     */
    public function testGetRejectsInvalidKeys(string $key): void
    {
        foreach ($this->createCaches() as $cache) {
            try {
                $cache->get($key);
                $this->fail(sprintf('%s should reject key "%s"', $cache::class, $key));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('is invalid', $e->getMessage());
            }
        }
    }

    /**
     * @dataProvider invalidKeys
     */
    public function testSetRejectsInvalidKeys(string $key): void
    {
        foreach ($this->createCaches() as $cache) {
            try {
                $cache->set($key, 'value');
                $this->fail(sprintf('%s should reject key "%s"', $cache::class, $key));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('is invalid', $e->getMessage());
            }
        }
    }

    public function testSetMultipleRejectsInvalidKeyWithoutPartialWrites(): void
    {
        foreach ($this->createCaches() as $cache) {
            try {
                $cache->setMultiple(['ok' => 1, '' => 2]);
                $this->fail(sprintf('%s should reject invalid key in setMultiple', $cache::class));
            } catch (InvalidArgumentException) {
                // 已校验合法的 'ok' 不应被写入
                $this->assertFalse($cache->has('ok'), $cache::class.' partially wrote before failing');
            }
        }
    }

    public function testGetMultipleRejectsInvalidKeyWithoutPartialResults(): void
    {
        foreach ($this->createCaches() as $cache) {
            $cache->set('ok', 1);

            try {
                $cache->getMultiple(['ok', '/']);
                $this->fail(sprintf('%s should reject invalid key in getMultiple', $cache::class));
            } catch (InvalidArgumentException) {
                // 异常抛出即整体失败：不会返回部分结果集
                $this->assertTrue(true);
            }
        }
    }

    public function testDeleteMultipleRejectsInvalidKeyWithoutPartialDeletes(): void
    {
        foreach ($this->createCaches() as $cache) {
            $cache->set('a', 1);
            $cache->set('b', 2);

            try {
                $cache->deleteMultiple(['a', '']);
                $this->fail(sprintf('%s should reject invalid key in deleteMultiple', $cache::class));
            } catch (InvalidArgumentException) {
                // 已校验合法的 'a' 不应被删除
                $this->assertTrue($cache->has('a'), $cache::class.' partially deleted before failing');
            }
        }
    }

    public function testRejectsNonStringKey(): void
    {
        foreach ($this->createCaches() as $cache) {
            try {
                /** @phpstan-ignore-next-line 传入非法类型正是要验证的场景 */
                $cache->getMultiple([1.5]);
                $this->fail(sprintf('%s should reject float key', $cache::class));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Cache key must be a non-empty string', $e->getMessage());
            }
        }
    }

    public function testAcceptsValidKeys(): void
    {
        foreach ($this->createCaches() as $cache) {
            $this->assertTrue($cache->set('ns/key', 'v'));
            $this->assertSame('v', $cache->get('ns/key'));
            $this->assertTrue($cache->has('ns/key'));

            $this->assertTrue($cache->setMultiple(['a' => 1, 'b' => 2]));
            $this->assertSame(['a' => 1, 'b' => 2], $cache->getMultiple(['a', 'b']));
            $this->assertSame(2, $cache->get('b'));
            $this->assertTrue($cache->deleteMultiple(['a', 'b']));
            $this->assertFalse($cache->has('a'));
        }
    }

    /**
     * 异常同时实现 PSR-6 与 PSR-16 的标记接口：按各自规范捕获都能命中.
     */
    public function testExceptionImplementsBothPsrInterfaces(): void
    {
        $cache = new ArrayCache();

        try {
            $cache->get('');
            $this->fail('should reject empty key');
        } catch (\Psr\Cache\InvalidArgumentException $e) {
            $this->assertInstanceOf(\Psr\SimpleCache\InvalidArgumentException::class, $e);
        }
    }

    /**
     * PSR-16 的键必须是 string：此前 ArrayCache/SimpleCache 接受 int、
     * ChainedCache/SwooleTableCache 拒绝 int，键类型契约分裂。
     * 原 testArrayCacheAcceptsIntegerKeys 断言固化了「ArrayCache 接受 int
     * 键」这一与 PSR-16 不符的行为，现统一为拒绝.
     */
    public function testArrayCacheRejectsIntegerKeys(): void
    {
        $cache = new ArrayCache();

        $this->expectException(\Psr\SimpleCache\InvalidArgumentException::class);
        $cache->set(0, 'zero');
    }
}
