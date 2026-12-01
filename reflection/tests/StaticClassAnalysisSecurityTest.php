<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\analysis\StaticClassAnalyzer;
use PHPUnit\Framework\TestCase;

class StaticClassAnalysisSecurityTest extends TestCase
{
    public function testDoesNotExecuteCodeWithSideEffects(): void
    {
        $code = '<?php
        namespace TestSideEffects;
        class SideEffects {
            public function __construct() {
                // Try to write file
                @file_put_contents("/tmp/test-side-effects", "executed");
                // Try to connect to network
                @fsockopen("evil.com", 80);
                // Try to execute shell command
                @shell_exec("echo hacked");
            }
        }';

        $analyzer = new StaticClassAnalyzer();
        $file = $this->createTempFile($code);

        // Should analyze without executing code
        $classes = $analyzer->analyzeFile($file);

        // Verify side effects didn't occur
        $this->assertFileDoesNotExist('/tmp/test-side-effects');
        $this->assertCount(1, $classes);
    }

    public function testHandlesSyntaxErrorsGracefully(): void
    {
        $code = '<?php
        namespace TestSyntax;
        class Broken {
            public function method() {
                // Fatal syntax error
                $x = [
        ';

        $analyzer = new StaticClassAnalyzer();
        $file = $this->createTempFile($code);

        // Should not throw exception
        $classes = $analyzer->analyzeFile($file);
        $this->assertIsArray($classes);
        $this->assertCount(0, $classes);
    }

    public function testHandlesMalformedFiles(): void
    {
        // Binary content disguised as PHP
        $binary = "\xFF\xD8\xFF\xE0\x00\x10JFIF";
        $analyzer = new StaticClassAnalyzer();
        $file = $this->createTempFile($binary);

        $classes = $analyzer->analyzeFile($file);
        $this->assertIsArray($classes);
        $this->assertCount(0, $classes);
    }

    public function testHandlesEmptyFile(): void
    {
        $code = '';
        $analyzer = new StaticClassAnalyzer();
        $file = $this->createTempFile($code);

        $classes = $analyzer->analyzeFile($file);
        $this->assertIsArray($classes);
        $this->assertCount(0, $classes);
    }

    public function testHandlesOnlyPhpTag(): void
    {
        $code = '<?php';
        $analyzer = new StaticClassAnalyzer();
        $file = $this->createTempFile($code);

        $classes = $analyzer->analyzeFile($file);
        $this->assertIsArray($classes);
        $this->assertCount(0, $classes);
    }

    public function testHandlesNonExistentFile(): void
    {
        $analyzer = new StaticClassAnalyzer();
        $classes = $analyzer->analyzeFile('/nonexistent/file.php');

        $this->assertIsArray($classes);
        $this->assertCount(0, $classes);
    }

    /**
     * 目录白名单必须按目录边界匹配：/app/src-evil 与 /app/src 只是共享字符串
     * 前缀，裸前缀匹配会让白名单失效。
     */
    public function testRejectsSiblingDirectorySharingPrefix(): void
    {
        $baseDir = sys_get_temp_dir().'/sec-base-'.uniqid();
        $siblingDir = $baseDir.'-evil';
        mkdir($baseDir, 0777, true);
        mkdir($siblingDir, 0777, true);
        file_put_contents($siblingDir.'/Evil.php', '<?php namespace SecEvil; class Evil {}');
        register_shutdown_function(function () use ($baseDir, $siblingDir) {
            @unlink($siblingDir.'/Evil.php');
            @unlink($baseDir);
            @rmdir($siblingDir);
        });

        $analyzer = new StaticClassAnalyzer(allowedBasePath: $baseDir);

        $this->expectException(\InvalidArgumentException::class);
        $analyzer->analyzeFile($siblingDir.'/Evil.php');
    }

    public function testAllowsFileInsideBasePath(): void
    {
        $baseDir = sys_get_temp_dir().'/sec-base-'.uniqid();
        $subDir = $baseDir.'/src';
        mkdir($subDir, 0777, true);
        file_put_contents($subDir.'/Good.php', '<?php namespace SecGood; class Good {}');
        register_shutdown_function(function () use ($baseDir, $subDir) {
            @unlink($subDir.'/Good.php');
            @rmdir($subDir);
            @rmdir($baseDir);
        });

        $analyzer = new StaticClassAnalyzer(allowedBasePath: $baseDir);

        $classes = $analyzer->analyzeFile($subDir.'/Good.php');
        $this->assertCount(1, $classes);
        $this->assertEquals('SecGood\\Good', $classes[0]->getClassName());
    }

    public function testDoesNotExecuteEvalInCode(): void
    {
        $code = '<?php
        namespace TestEval;
        class HasEval {
            public function __construct() {
                $cmd = "ls";
                eval("system(\$cmd);");
            }
        }';

        $analyzer = new StaticClassAnalyzer();
        $file = $this->createTempFile($code);

        // Should analyze without executing eval
        $classes = $analyzer->analyzeFile($file);

        $this->assertCount(1, $classes);
        $this->assertEquals('TestEval\\HasEval', $classes[0]->getClassName());
    }

    public function testDoesNotExecuteSystemCalls(): void
    {
        $code = '<?php
        namespace TestSystem;
        class HasSystemCall {
            public function __construct() {
                system("rm -rf /");
            }
        }';

        $analyzer = new StaticClassAnalyzer();
        $file = $this->createTempFile($code);

        // Should analyze without executing system
        $classes = $analyzer->analyzeFile($file);

        $this->assertCount(1, $classes);
        // If this test completes, system() was not called
    }

    private function createTempFile(string $content): string
    {
        $path = sys_get_temp_dir().'/security-test-'.uniqid().'.php';
        file_put_contents($path, $content);
        register_shutdown_function(function () use ($path) {
            @unlink($path);
        });

        return $path;
    }
}
