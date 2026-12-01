<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\analysis\ClassMetadata;
use kuiper\reflection\analysis\StaticClassAnalyzer;
use kuiper\reflection\exception\FileNotFoundException;
use kuiper\reflection\exception\SyntaxErrorException;
use PHPUnit\Framework\TestCase;

class StaticClassAnalyzerTest extends TestCase
{
    private StaticClassAnalyzer $analyzer;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->analyzer = new StaticClassAnalyzer();
        $this->tempDir = sys_get_temp_dir().'/kuiper-static-test-'.uniqid();
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $files = glob($this->tempDir.'/*');
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->tempDir);
    }

    public function testAnalyzeSimpleClass(): void
    {
        $code = '<?php
        namespace App\\Models;
        class User {
            public function __construct(private string $name) {}
        }';

        $file = $this->createTestFile('User.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $this->assertCount(1, $classes);
        $this->assertEquals('App\\Models\\User', $classes[0]->getClassName());
        $this->assertEquals('App\\Models', $classes[0]->getNamespace());
        $this->assertEquals('class', $classes[0]->getType());
    }

    public function testAnalyzeInterface(): void
    {
        $code = '<?php
        namespace App\\Contracts;
        interface UserRepositoryInterface {
            public function find(int $id): ?User;
        }';

        $file = $this->createTestFile('UserRepositoryInterface.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $this->assertEquals('interface', $classes[0]->getType());
    }

    public function testAnalyzeTrait(): void
    {
        $code = '<?php
        namespace App\\Traits;
        trait Loggable {
            public function log(string $message): void {
                echo $message;
            }
        }';

        $file = $this->createTestFile('Loggable.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $this->assertEquals('trait', $classes[0]->getType());
        $this->assertEquals('App\\Traits\\Loggable', $classes[0]->getClassName());
    }

    public function testAnalyzeClassWithInheritance(): void
    {
        $code = '<?php
        namespace App\\Models;
        class Admin extends User implements \\Serializable, \\JsonSerializable {
            use \\App\\Traits\\Loggable;
        }';

        $file = $this->createTestFile('Admin.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $this->assertEquals('App\\Models\\User', $classes[0]->getParentClass());
        $this->assertContains('Serializable', $classes[0]->getInterfaces());
        $this->assertContains('JsonSerializable', $classes[0]->getInterfaces());

        // Debug: print actual traits
        // var_dump($classes[0]->getTraits());

        $this->assertContains('App\\Traits\\Loggable', $classes[0]->getTraits());
    }

    public function testAnalyzeClassWithModifiers(): void
    {
        $code = '<?php
        namespace App\\Models;
        abstract class AbstractService {
            final public function execute() {}
        }

        readonly class DataObject {
            public function __construct(public string $name) {}
        }';

        $file = $this->createTestFile('Modifiers.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $this->assertTrue($classes[0]->isAbstract());
        $this->assertFalse($classes[0]->isFinal()); // Class is not final, only method is
        $this->assertTrue($classes[1]->isReadonly());
    }

    public function testDoesNotExecuteMaliciousCode(): void
    {
        $maliciousCode = '<?php
        namespace Malicious;
        class Dangerous {
            public function __construct() {
                file_put_contents("/tmp/breakout.txt", "code executed!");
            }
        }';

        $file = $this->createTestFile('Malicious.php', $maliciousCode);
        $classes = $this->analyzer->analyzeFile($file);

        // File should not be created
        $this->assertFileDoesNotExist('/tmp/breakout.txt');
        $this->assertCount(1, $classes);
        $this->assertEquals('Malicious\\Dangerous', $classes[0]->getClassName());
    }

    public function testHandlesParseErrors(): void
    {
        $invalidCode = '<?php
        class Broken {
            // Missing closing brace
        ';

        $file = $this->createTestFile('Broken.php', $invalidCode);
        $classes = $this->analyzer->analyzeFile($file);

        // Should return empty array, not throw exception
        $this->assertIsArray($classes);
        $this->assertCount(0, $classes);
    }

    public function testFailOnErrorThrowsSyntaxErrorForBrokenFile(): void
    {
        $invalidCode = '<?php
        class Broken {
        ';

        $file = $this->createTestFile('Broken.php', $invalidCode);
        $analyzer = new StaticClassAnalyzer(failOnError: true);

        $this->expectException(SyntaxErrorException::class);
        $analyzer->analyzeFile($file);
    }

    public function testFailOnErrorThrowsFileNotFoundForMissingFile(): void
    {
        $analyzer = new StaticClassAnalyzer(failOnError: true);

        $this->expectException(FileNotFoundException::class);
        $analyzer->analyzeFile($this->tempDir.'/does-not-exist.php');
    }

    public function testAnalyzesMultipleClassesInOneFile(): void
    {
        $code = '<?php
        namespace App;
        class Foo {}
        class Bar {}
        interface Baz {}';

        $file = $this->createTestFile('Multiple.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $this->assertCount(3, $classes);

        $classNames = array_map(fn ($m) => $m->getClassName(), $classes);
        $this->assertContains('App\\Foo', $classNames);
        $this->assertContains('App\\Bar', $classNames);
        $this->assertContains('App\\Baz', $classNames);
    }

    public function testMetadataToArrayAndBack(): void
    {
        $metadata = new ClassMetadata(
            'App\\Models\\User',
            'App\\Models',
            '/path/to/User.php',
            'class',
            'App\\Models\\BaseModel',
            ['Serializable', 'JsonSerializable'],
            ['Loggable'],
            true,
            false,
            false
        );

        $array = $metadata->toArray();
        $restored = ClassMetadata::fromArray($array);

        $this->assertEquals($metadata->getClassName(), $restored->getClassName());
        $this->assertEquals($metadata->getNamespace(), $restored->getNamespace());
        $this->assertEquals($metadata->getParentClass(), $restored->getParentClass());
        $this->assertEquals($metadata->getInterfaces(), $restored->getInterfaces());
        $this->assertEquals($metadata->getTraits(), $restored->getTraits());
        $this->assertEquals($metadata->isAbstract(), $restored->isAbstract());
        $this->assertEquals($metadata->isFinal(), $restored->isFinal());
        $this->assertEquals($metadata->isReadonly(), $restored->isReadonly());
    }

    public function testAnalyzeDirectory(): void
    {
        $this->createTestFile('User.php', '<?php namespace App; class User {}');
        $this->createTestFile('Product.php', '<?php namespace App; class Product {}');

        $classes = $this->analyzer->analyzeDirectory($this->tempDir);

        $this->assertCount(2, $classes);
        $this->assertArrayHasKey('App\\User', $classes);
        $this->assertArrayHasKey('App\\Product', $classes);
    }

    private function createTestFile(string $name, string $content): string
    {
        $path = $this->tempDir.'/'.$name;
        file_put_contents($path, $content);

        return $path;
    }
}
