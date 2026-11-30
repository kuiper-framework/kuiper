<?php

declare(strict_types=1);

namespace kuiper\reflection\integration;

use Composer\Autoload\ClassLoader;
use kuiper\reflection\ReflectionNamespace;
use PHPUnit\Framework\TestCase;

class ReflectionNamespaceTest extends TestCase
{
    private ReflectionNamespace $reflectionNamespace;
    private string $tempDir;

    protected function setUp(): void
    {
        // 创建一个模拟的 ClassLoader
        $this->reflectionNamespace = new ReflectionNamespace(new ClassLoader());
        $this->tempDir = $this->createTempDirectory();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    // 辅助方法
    private function invokePrivateMethod(object $object, string $methodName, array $args = []): mixed
    {
        $method = new \ReflectionMethod($object, $methodName);
        $method->setAccessible(true);

        return $method->invoke($object, ...$args);
    }

    private function createTempDirectory(): string
    {
        $dir = sys_get_temp_dir().'/test_reflection_'.uniqid('', true);
        mkdir($dir, 0777, true);

        return $dir;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir.'/'.$file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }

        rmdir($dir);
    }

    private function createTestClassFile(string $dir, string $className, string $content): string
    {
        $fileName = $dir.'/'.$className.'.php';
        file_put_contents($fileName, $content);

        return $fileName;
    }

    public function testRegisterNamespace(): void
    {
        $result = $this->reflectionNamespace->register('TestApp', $this->tempDir);

        $this->assertSame($this->reflectionNamespace, $result);
    }

    public function testRegisterMultipleNamespaces(): void
    {
        $this->reflectionNamespace->register('TestApp1', $this->tempDir.'/dir1');
        $this->reflectionNamespace->register('TestApp2', $this->tempDir.'/dir2');

        // 注册不会抛出异常
        $this->assertTrue(true);
    }

    public function testNormalizeNamespace(): void
    {
        // 通过 register 方法间接测试 normalizeNamespace
        $this->reflectionNamespace->register('TestApp\\', $this->tempDir);
        $this->reflectionNamespace->register('\\TestApp', $this->tempDir);
        $this->reflectionNamespace->register('TestApp', $this->tempDir);

        // 所有格式都应该接受
        $this->assertTrue(true);
    }

    public function testGetClassMetadataFromEmptyDirectory(): void
    {
        $this->markTestSkipped('getClassMetadata() method does not exist on ReflectionNamespace');
    }

    public function testGetClassMetadataFromNonExistentDirectory(): void
    {
        $this->markTestSkipped('getClassMetadata() method does not exist on ReflectionNamespace');
    }

    public function testGetClassMetadataFromSingleFile(): void
    {
        $this->markTestSkipped('getClassMetadata() method does not exist on ReflectionNamespace');
    }

    public function testGetClassMetadataFromMultipleFiles(): void
    {
        $this->markTestSkipped('getClassMetadata() method does not exist on ReflectionNamespace');
    }

    public function testGetClassMetadataCachesResults(): void
    {
        $this->markTestSkipped('getClassMetadata() method does not exist on ReflectionNamespace');
    }

    public function testGetClassesReturnsReflectionClassArray(): void
    {
        // 创建可以被实际加载的类
        $content = "<?php\nnamespace TestApp;\nclass TestClass {\n    public function test() {}\n}\n";
        $this->createTestClassFile($this->tempDir, 'TestClass', $content);

        // 注册到 ClassLoader 以便可以加载
        $loader = new ClassLoader();
        $loader->addPsr4('TestApp\\', $this->tempDir);
        $loader->register();

        try {
            $this->reflectionNamespace->register('TestApp', $this->tempDir);
            $classes = $this->reflectionNamespace->getClasses(['TestApp']);

            $this->assertIsArray($classes);
            $this->assertArrayHasKey('TestApp\TestClass', $classes);
            // getClasses() returns ClassMetadata instances (implements ReflectionClassInterface)
            // not native \ReflectionClass instances
            $this->assertInstanceOf(\kuiper\reflection\ReflectionClassInterface::class, $classes['TestApp\TestClass']);
        } finally {
            $loader->unregister();
        }
    }

    public function testConstructorWithFileCache(): void
    {
        $cache = $this->createMock('Psr\Cache\CacheItemPoolInterface');
        $loader = new ClassLoader();

        $reflectionNamespace = new ReflectionNamespace($loader, $cache);

        $this->assertInstanceOf(ReflectionNamespace::class, $reflectionNamespace);
    }

    public function testConstructorWithStaticAnalyzer(): void
    {
        $analyzer = $this->createMock('kuiper\reflection\analysis\StaticClassAnalyzer');
        $loader = new ClassLoader();

        $reflectionNamespace = new ReflectionNamespace($loader, null, $analyzer);

        $this->assertInstanceOf(ReflectionNamespace::class, $reflectionNamespace);
    }

    public function testConstructorWithAllDependencies(): void
    {
        $cache = $this->createMock('Psr\Cache\CacheItemPoolInterface');
        $analyzer = $this->createMock('kuiper\reflection\analysis\StaticClassAnalyzer');
        $loader = new ClassLoader();

        $reflectionNamespace = new ReflectionNamespace($loader, $cache, $analyzer);

        $this->assertInstanceOf(ReflectionNamespace::class, $reflectionNamespace);
    }

    public function testGetFileSignatures(): void
    {
        // 创建测试文件
        $content = "<?php\nnamespace TestApp;\nclass TestClass {}\n";
        $this->createTestClassFile($this->tempDir, 'TestClass', $content);

        // 等待一秒以确保文件时间戳不同
        sleep(1);

        // 通过反射调用私有方法测试
        $signatures = $this->invokePrivateMethod(
            $this->reflectionNamespace,
            'getFileSignatures',
            [[$this->tempDir]]
        );

        $this->assertIsArray($signatures);
        $this->assertNotEmpty($signatures);
        // 验证签名包含文件路径作为键和修改时间作为值
        foreach ($signatures as $path => $mtime) {
            $this->assertIsString($path);
            $this->assertIsInt($mtime);
            break; // 只需要验证一个
        }
    }

    public function testGetSourcePaths(): void
    {
        mkdir($this->tempDir.'/models', 0777, true);
        $this->reflectionNamespace->register('TestApp\\Models', $this->tempDir.'/models');
        $this->reflectionNamespace->register('TestApp', $this->tempDir);

        $paths = $this->invokePrivateMethod(
            $this->reflectionNamespace,
            'getSourcePaths',
            [['TestApp\\Models']]
        );

        $this->assertIsArray($paths);
        $this->assertNotEmpty($paths);
    }

    public function testConstructorWithClassLoader(): void
    {
        $loader = new ClassLoader();
        $reflectionNamespace = new ReflectionNamespace($loader);

        $this->assertInstanceOf(ReflectionNamespace::class, $reflectionNamespace);
    }
}
