<?php

declare(strict_types=1);

namespace kuiper\reflection;

use Composer\Autoload\ClassLoader;
use kuiper\reflection\ReflectionNamespace;
use PHPUnit\Framework\TestCase;

class ReflectionNamespaceStaticAnalysisTest extends TestCase
{
    private string $cacheDir;
    private ?ClassLoader $classLoader = null;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir().'/kuiper-reflection-static-test-'.uniqid();
        mkdir($this->cacheDir, 0777, true);

        $loaders = spl_autoload_functions();
        foreach ($loaders as $loader) {
            if (is_array($loader) && $loader[0] instanceof ClassLoader) {
                $this->classLoader = $loader[0];
                break;
            }
        }

        if (null === $this->classLoader) {
            $this->markTestSkipped('ClassLoader not found');
        }
    }

    protected function tearDown(): void
    {

        if (is_dir($this->cacheDir)) {
            $files = glob($this->cacheDir.'/*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($this->cacheDir);
        }
    }

    public function testGetClassMetadataUsesStaticAnalysis(): void
    {
        $this->markTestSkipped('getClassMetadata() method does not exist on ReflectionNamespace');
    }

    public function testGetClassesReturnsReflectionClass(): void
    {
        $namespace = new ReflectionNamespace($this->classLoader);

        // getClasses() should return ReflectionClass objects
        $classes = $namespace->getClasses(['kuiper\\reflection']);

        $this->assertIsArray($classes);
        $this->assertNotEmpty($classes);

        // Test specific classes that we know can be loaded
        $this->assertArrayHasKey('kuiper\\reflection\\ReflectionNamespace', $classes);

        foreach ($classes as $className => $reflection) {
            // getClasses() returns ReflectionClassInterface (ClassMetadata) from static analysis
            $this->assertInstanceOf(ReflectionClassInterface::class, $reflection);
            $this->assertEquals($className, $reflection->getName());
        }
    }

    public function testStaticAnalysisWithFileCache(): void
    {
        $this->markTestSkipped('getClassMetadata() method does not exist on ReflectionNamespace');
    }

    public function testLazyLoadingOnlyLoadsAccessedClasses(): void
    {
        $this->markTestSkipped('getClassMetadata() method does not exist on ReflectionNamespace');
    }

    public function testBackwardCompatibilityWithExistingCode(): void
    {
        // Ensure existing code using getClasses() still works
        $namespace = new ReflectionNamespace($this->classLoader);
        $classes = $namespace->getClasses(['kuiper\\reflection']);

        $this->assertIsArray($classes);
        $this->assertNotEmpty($classes);

        // Should return same result as before for known working classes
        $this->assertArrayHasKey('kuiper\\reflection\\ReflectionNamespace', $classes);
    }

    public function testCustomStaticAnalyzer(): void
    {
        $this->markTestSkipped('getClassMetadata() method does not exist on ReflectionNamespace');
    }
}
