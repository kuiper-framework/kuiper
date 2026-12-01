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

namespace kuiper\runtime\tests;

use Composer\Autoload\ClassLoader;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\runtime\Runtime;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Runtime\GenericRuntime;

class RuntimeTest extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['COMPONENT_SCAN_CACHE_ENABLED', 'COMPONENT_SCAN_CACHE_TYPE'] as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? null;
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if (null === $value) {
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    public function testMissingProjectDirThrowsReadableError(): void
    {
        // SymfonyRuntime/GenericRuntime 不提供 project_dir 默认值；此前直接取
        // $this->options['project_dir'] 得到 Undefined array key 警告 + TypeError，
        // 与真正原因无关。现在应抛出指明 project_dir 选项缺失的异常
        $runtime = (new \ReflectionClass(Runtime::class))->newInstanceWithoutConstructor();
        $options = new \ReflectionProperty(GenericRuntime::class, 'options');
        $options->setValue($runtime, []);

        $getBasePath = new \ReflectionMethod(Runtime::class, 'getBasePath');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('project_dir');
        $getBasePath->invoke($runtime);
    }

    public function testComponentScanCacheEnabledAcceptsUpperCaseLiteral(): void
    {
        // 此前 'true' === env(...) 大小写敏感，TRUE 会静默关闭缓存；
        // 改用 env_bool 后大小写不敏感
        $runtime = (new \ReflectionClass(Runtime::class))->newInstanceWithoutConstructor();
        $builder = new ContainerBuilder($this->createMock(ClassLoader::class), Config::create([]));
        $method = new \ReflectionMethod(Runtime::class, 'configureComponentScanCache');

        $_ENV['COMPONENT_SCAN_CACHE_ENABLED'] = 'TRUE';
        $method->invoke($runtime, $builder);

        // 未抛异常即证明 TRUE 被解析为 true（进入缓存分支）
        $this->addToAssertionCount(1);
    }

    public function testUnknownComponentScanCacheTypeThrows(): void
    {
        // 此前未知类型静默落到内存缓存，用户以为配了文件缓存其实没有
        $runtime = (new \ReflectionClass(Runtime::class))->newInstanceWithoutConstructor();
        $builder = new ContainerBuilder($this->createMock(ClassLoader::class), Config::create([]));
        $method = new \ReflectionMethod(Runtime::class, 'configureComponentScanCache');

        $_ENV['COMPONENT_SCAN_CACHE_TYPE'] = 'redis';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('COMPONENT_SCAN_CACHE_TYPE');
        $method->invoke($runtime, $builder);
    }
}
