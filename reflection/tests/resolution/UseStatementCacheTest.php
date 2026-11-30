<?php

declare(strict_types=1);

namespace kuiper\reflection\resolution;

use kuiper\reflection\resolution\UseStatementCache;
use kuiper\reflection\resolution\UseStatementMap;
use kuiper\reflection\resolution\fixtures\SimpleCacheItemPool;
use PHPUnit\Framework\TestCase;

class UseStatementCacheTest extends TestCase
{
    private string $tempFile;
    private UseStatementCache $cache;

    protected function setUp(): void
    {
        $this->tempFile = sys_get_temp_dir().'/test_use_'.uniqid().'.php';
        file_put_contents($this->tempFile, <<<'PHP'
<?php
namespace App\Models;

use DateTime;
use PHPUnit\Framework\TestCase;
use function strlen;
use const PHP_VERSION;
PHP
);
        $this->cache = new UseStatementCache();
    }

    protected function tearDown(): void
    {
        if (file_exists($this->tempFile)) {
            unlink($this->tempFile);
        }
        $this->cache->clearMemoryCache();
    }

    public function testGetUseStatementsWithoutCache(): void
    {
        $map = $this->cache->getUseStatements($this->tempFile);

        $this->assertInstanceOf(UseStatementMap::class, $map);
        $this->assertEquals('App\Models', $map->getNamespace());
        $this->assertEquals(['DateTime' => 'DateTime', 'TestCase' => 'PHPUnit\Framework\TestCase'], $map->getClassAliases());
    }

    public function testGetUseStatementsUsesMemoryCache(): void
    {
        $map1 = $this->cache->getUseStatements($this->tempFile);
        $map2 = $this->cache->getUseStatements($this->tempFile);

        // Should return the same instance from memory cache
        $this->assertSame($map1, $map2);
    }

    public function testClearMemoryCache(): void
    {
        $map1 = $this->cache->getUseStatements($this->tempFile);
        $this->cache->clearMemoryCache();
        $map2 = $this->cache->getUseStatements($this->tempFile);

        // Should return different instances after clearing
        $this->assertNotSame($map1, $map2);
    }

    public function testGetUseStatementsWithPersistentCache(): void
    {
        $persistentCache = new SimpleCacheItemPool();
        $cache = new UseStatementCache($persistentCache);
        $map = $cache->getUseStatements($this->tempFile);

        $this->assertInstanceOf(UseStatementMap::class, $map);
        $this->assertEquals('App\Models', $map->getNamespace());

        // Verify cache has data
        $this->assertTrue($persistentCache->hasData());
    }

    public function testGetUseStatementsFromPersistentCache(): void
    {
        $persistentCache = new SimpleCacheItemPool();
        $cache = new UseStatementCache($persistentCache);

        // First call - should parse file
        $map1 = $cache->getUseStatements($this->tempFile);
        $classes1 = $map1->getClassAliases();

        // Clear memory cache
        $cache->clearMemoryCache();

        // Second call - should use persistent cache
        $map2 = $cache->getUseStatements($this->tempFile);
        $classes2 = $map2->getClassAliases();

        $this->assertEquals($classes1, $classes2);
    }

    public function testPersistentCacheInvalidatedOnFileChange(): void
    {
        $persistentCache = new SimpleCacheItemPool();
        $cache = new UseStatementCache($persistentCache);

        // First call
        $cache->getUseStatements($this->tempFile);
        $cache->clearMemoryCache();

        // Modify file - delete and recreate to ensure mtime increases
        sleep(1);
        unlink($this->tempFile);
        file_put_contents($this->tempFile, '<?php namespace App; use ArrayObject;');

        // Second call should reparse (file changed)
        $map = $cache->getUseStatements($this->tempFile);
        $this->assertEquals('App', $map->getNamespace());
    }

    public function testPersistentCacheInvalidatedOnFileDeletion(): void
    {
        $persistentCache = new SimpleCacheItemPool();
        $cache = new UseStatementCache($persistentCache);

        // First call
        $cache->getUseStatements($this->tempFile);
        $cache->clearMemoryCache();

        // Delete file
        unlink($this->tempFile);

        // Second call should return empty map (file doesn't exist)
        $map = $cache->getUseStatements($this->tempFile);
        $this->assertInstanceOf(UseStatementMap::class, $map);
    }

    public function testGetUseStatementsWithNonExistentFile(): void
    {
        $nonExistentFile = sys_get_temp_dir().'/non_existent_'.uniqid().'.php';
        $map = $this->cache->getUseStatements($nonExistentFile);

        $this->assertInstanceOf(UseStatementMap::class, $map);
        $this->assertEquals('', $map->getNamespace());
        $this->assertEquals([], $map->getClassAliases());
    }
}
