<?php

declare(strict_types=1);

namespace kuiper\reflection;

use Composer\Autoload\ClassLoader;
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\FileDriver;
use PHPUnit\Framework\TestCase;

/**
 * 文件型元数据缓存命中后，类名键必须保持为 class-string。
 *
 * 曾经的回归：重建 ClassMetadata 时用 $metadata[] 追加，键变成从 0 开始的整数，
 * ComponentScanner 把整数当类名传给 shouldIgnore(): string，容器构建直接 TypeError。
 */
class ReflectionNamespaceFileCacheTest extends TestCase
{
    private string $sourceDir;

    private string $cacheDir;

    private string $namespace;

    protected function setUp(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $this->namespace = 'KuiperProbe'.$suffix.'\\';
        $this->sourceDir = sys_get_temp_dir() . '/kuiper-probe-src-' . $suffix;
        $this->cacheDir = sys_get_temp_dir() . '/kuiper-probe-cache-' . $suffix;
        mkdir($this->sourceDir, 0775, true);
        file_put_contents(
            $this->sourceDir . '/Probed.php',
            "<?php\n\nnamespace " . rtrim($this->namespace, '\\') . ";\n\nclass Probed\n{\n}\n"
        );
    }

    protected function tearDown(): void
    {
        foreach (glob($this->sourceDir . '/*.php') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->sourceDir);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->cacheDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        @rmdir($this->cacheDir);
    }

    public function testCacheHitKeepsClassNameKeys(): void
    {
        $loader = new ClassLoader();
        $loader->addPsr4($this->namespace, $this->sourceDir);
        $pool = new CacheItemPool(new FileDriver(['dir' => $this->cacheDir]));

        $coldKeys = array_keys((new ReflectionNamespace($loader, $pool))->register($this->namespace, $this->sourceDir)->getClasses([$this->namespace]));
        $warmKeys = array_keys((new ReflectionNamespace($loader, $pool))->register($this->namespace, $this->sourceDir)->getClasses([$this->namespace]));

        $this->assertSame([$this->namespace . 'Probed'], $coldKeys);
        $this->assertSame($coldKeys, $warmKeys);
    }
}
