<?php

declare(strict_types=1);

namespace kuiper\cache\tests\invalidation;

use kuiper\cache\ArrayCache;
use kuiper\cache\ChainedCache;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

final class RecordingCache implements CacheInterface
{
    public array $deleted = [];

    public int $cleared = 0;

    public function get(string $key, mixed $default = null): mixed
    {
        return null;
    }

    public function set(string $key, mixed $value, int|\DateInterval|null $ttl = null): bool
    {
        return true;
    }

    public function delete(string $key): bool
    {
        $this->deleted[] = $key;

        return true;
    }

    public function clear(): bool
    {
        ++$this->cleared;

        return true;
    }

    /**
     * @param iterable<int|string> $keys
     *
     * @return iterable<string, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        return [];
    }

    /**
     * @param iterable<string, mixed> $values
     */
    public function setMultiple(iterable $values, int|\DateInterval|null $ttl = null): bool
    {
        return true;
    }

    /**
     * @param iterable<int|string> $keys
     */
    public function deleteMultiple(iterable $keys): bool
    {
        return true;
    }

    public function has(string $key): bool
    {
        return false;
    }
}

/**
 * ChainedCache::invalidateLocal()/clearLocal() 只应清理「本地」层
 * （LocalInvalidationInterface 实现），共享层包装（如 SimpleCache over Redis）
 * 必须被跳过——这是失效广播不产生回环的关键约束.
 */
final class ChainedLocalInvalidationTest extends TestCase
{
    public function testInvalidateLocalOnlyTouchesLocalLayers(): void
    {
        $local = new ArrayCache(ttl: 60);
        $shared = new RecordingCache(); // 模拟共享层（不实现 LocalInvalidationInterface）
        $chained = new ChainedCache([$local, $shared]);

        $local->set('a/b', 'v', 60);
        $chained->invalidateLocal('a/b');

        $this->assertFalse($local->has('a/b'), '本地层应被失效');
        $this->assertSame([], $shared->deleted, '共享层不应被触碰（防广播回环）');
    }

    public function testClearLocalOnlyTouchesLocalLayers(): void
    {
        $local = new ArrayCache(ttl: 60);
        $shared = new RecordingCache();
        $chained = new ChainedCache([$local, $shared]);

        $local->set('a/b', 'v', 60);
        $chained->clearLocal();

        $this->assertFalse($local->has('a/b'), '本地层应被清空');
        $this->assertSame(0, $shared->cleared, '共享层不应被触碰');
    }

    public function testNestedChainedCacheIsTreatedAsLocal(): void
    {
        $innerLocal = new ArrayCache(ttl: 60);
        $inner = new ChainedCache([$innerLocal, new RecordingCache()]);
        $outerShared = new RecordingCache();
        $outer = new ChainedCache([$inner, $outerShared]);

        $innerLocal->set('x/y', 'v', 60);
        $outer->invalidateLocal('x/y');

        $this->assertFalse($innerLocal->has('x/y'), '嵌套链的本地层应被失效');
        $this->assertSame([], $outerShared->deleted);
    }

    public function testInvalidateLocalRejectsInvalidKey(): void
    {
        $chained = new ChainedCache([new ArrayCache(ttl: 60)]);

        $this->expectException(\kuiper\cache\stash\InvalidArgumentException::class);
        $chained->invalidateLocal('');
    }
}
