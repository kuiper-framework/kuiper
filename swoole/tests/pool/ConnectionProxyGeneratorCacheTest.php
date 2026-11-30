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

namespace kuiper\swoole\pool;

use kuiper\swoole\pool\ConnectionProxyGenerator;
use PHPUnit\Framework\TestCase;

/**
 * ConnectionProxyGenerator：代理类的生成与缓存路径.
 *
 * 注意：代理类名由源类名哈希决定，在同一 PHP 进程内只会被加载一次，
 * 因此每个用例必须使用各自独立的源类，才能观察到「生成 → 写缓存文件」的行为。
 */
class ConnectionProxyGeneratorCacheTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cacheDir = sys_get_temp_dir().'/kuiper-proxy-cache-test-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->cacheDir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->cacheDir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $file) {
                if ($file->isDir()) {
                    rmdir($file->getPathname());
                } else {
                    unlink($file->getPathname());
                }
            }
            rmdir($this->cacheDir);
        }

        parent::tearDown();
    }

    public function testProxyClassNameIsDerivedFromSourceClass(): void
    {
        $generator = new ConnectionProxyGenerator($this->cacheDir);

        $proxyClass = $generator->generateProxyClass(ProxyCacheFixtureA::class);

        $this->assertStringStartsWith('KuiperGeneratedProxies\\ProxyCacheFixtureA_', $proxyClass);
        $this->assertTrue(class_exists($proxyClass, false), 'the generated proxy class should be loaded');
    }

    public function testProxyClassNameIsStableAcrossGenerators(): void
    {
        $first = (new ConnectionProxyGenerator($this->cacheDir))->generateProxyClass(ProxyCacheFixtureB::class);
        $second = (new ConnectionProxyGenerator($this->cacheDir))->generateProxyClass(ProxyCacheFixtureB::class);

        $this->assertSame($first, $second);
    }

    public function testGeneratedProxyFileIsCachedInCacheDirectory(): void
    {
        $generator = new ConnectionProxyGenerator($this->cacheDir);

        $proxyClass = $generator->generateProxyClass(ProxyCacheFixtureC::class);

        $expectedFile = $this->proxyFilePath($proxyClass);
        $this->assertFileExists($expectedFile);
        $this->assertStringContainsString(
            'class '.substr($proxyClass, strrpos($proxyClass, '\\') + 1),
            (string) file_get_contents($expectedFile)
        );
    }

    public function testExistingCacheFileIsReusedInsteadOfRegenerated(): void
    {
        $generator = new ConnectionProxyGenerator($this->cacheDir);
        $proxyClass = $generator->generateProxyClass(ProxyCacheFixtureD::class);

        $expectedFile = $this->proxyFilePath($proxyClass);
        $this->assertFileExists($expectedFile);

        // 把 mtime 往前推，确保「重新生成」与「复用缓存」可区分
        $mtime = (int) filemtime($expectedFile);
        touch($expectedFile, $mtime - 100);

        // 全新 generator 实例：代理类已加载 -> 直接复用代理类名，缓存文件不被改写
        $second = new ConnectionProxyGenerator($this->cacheDir);
        $this->assertSame($proxyClass, $second->generateProxyClass(ProxyCacheFixtureD::class));
        $this->assertSame($mtime - 100, (int) filemtime($expectedFile));
    }

    public function testClearCacheRemovesGeneratedFiles(): void
    {
        $generator = new ConnectionProxyGenerator($this->cacheDir);
        $generator->generateProxyClass(ProxyCacheFixtureE::class);

        $this->assertNotEmpty(glob($this->cacheDir.'/KuiperGeneratedProxies/*.php'));

        $generator->clearCache();

        $this->assertDirectoryDoesNotExist($this->cacheDir);
    }

    public function testConstructorCreatesCacheDirectory(): void
    {
        new ConnectionProxyGenerator($this->cacheDir);

        $this->assertDirectoryExists($this->cacheDir);
    }

    private function proxyFilePath(string $proxyClass): string
    {
        return $this->cacheDir.'/KuiperGeneratedProxies/'.substr($proxyClass, strrpos($proxyClass, '\\') + 1).'.php';
    }
}

/**
 * 代理生成的目标类（每个用例一个，避免代理类名在同一进程内重复加载）.
 */
class ProxyCacheFixtureA
{
    public function ping(): string
    {
        return 'pong';
    }
}

class ProxyCacheFixtureB
{
    public function ping(): string
    {
        return 'pong';
    }
}

class ProxyCacheFixtureC
{
    public function ping(): string
    {
        return 'pong';
    }
}

class ProxyCacheFixtureD
{
    public function ping(): string
    {
        return 'pong';
    }
}

class ProxyCacheFixtureE
{
    public function ping(): string
    {
        return 'pong';
    }
}
