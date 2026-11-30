<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\reflection\resolution\UseStatementCache;
use PHPUnit\Framework\TestCase;

class ReflectionDocBlockFactoryCacheTest extends TestCase
{
    private ReflectionDocBlockFactory $factory;

    protected function setUp(): void
    {
        // 每次测试前重置缓存
        $this->factory = new ReflectionDocBlockFactory(100, new UseStatementCache());
        $this->factory->clearCache();
    }

    public function testCacheStatsWithLRU(): void
    {
        $stats = $this->factory->getCacheStats();

        $this->assertEquals('lru', $stats['mode']);
        $this->assertEquals(100, $stats['max_size']);
    }

    public function testClearCache(): void
    {
        $stats = $this->factory->getCacheStats();
        $this->assertEquals(0, $stats['size']);

        $this->factory->clearCache();

        $stats = $this->factory->getCacheStats();
        $this->assertEquals(0, $stats['size']);
    }

    protected function tearDown(): void
    {
        // 重置缓存状态
        $this->factory->clearCache();
    }
}
