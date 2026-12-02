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

namespace kuiper\web\test;

use DI\Definition\Reference;
use kuiper\helper\Config;
use kuiper\web\exception\MissingPsr17ImplementationException;
use kuiper\web\HttpMessageFactoryConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

/**
 * HttpMessageFactoryConfiguration 的 PSR-17 装配与报错路径测试.
 *
 * 回归 v0.9.4-RC2 下游冒烟阻断 3：原实现的类级 #[ConditionalOnClass] 三个
 * 检测类全不命中时整个配置被静默跳过（getDefinitions() 不执行），PSR-17
 * 接口无绑定，用户只看到 PHP-DI 的 "not instantiable"，设计里的安装指引
 * 报错不可达。现改为 getDefinitions() 内检测，无实现时抛出
 * MissingPsr17ImplementationException（带安装指引）。
 *
 * 用注入 classExists 的方式模拟「无任何实现」环境——真实安装里
 * nyholm/psr7 是 kuiper/web 的硬依赖，报错分支是防御路径。
 */
class HttpMessageFactoryConfigurationTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        // env() 的取值顺序是 $_ENV → $_SERVER → getenv()，三者都要覆盖：
        // 其它测试可能把 WEB_HTTP_FACTORY 写进了这三处中的任意一处
        $this->previousEnv['WEB_HTTP_FACTORY'] = getenv('WEB_HTTP_FACTORY');
        unset($_ENV['WEB_HTTP_FACTORY'], $_SERVER['WEB_HTTP_FACTORY']);
        if (false !== getenv('WEB_HTTP_FACTORY')) {
            putenv('WEB_HTTP_FACTORY');
        }
    }

    protected function tearDown(): void
    {
        $value = $this->previousEnv['WEB_HTTP_FACTORY'];
        if (false === $value) {
            if (false !== getenv('WEB_HTTP_FACTORY')) {
                putenv('WEB_HTTP_FACTORY');
            }
        } else {
            putenv('WEB_HTTP_FACTORY='.$value);
        }
        unset($_ENV['WEB_HTTP_FACTORY'], $_SERVER['WEB_HTTP_FACTORY']);
    }

    public function testThrowsInstallGuidanceWhenNoImplementationFound(): void
    {
        $configuration = $this->createConfiguration(static fn (string $className): bool => false);

        $this->expectException(MissingPsr17ImplementationException::class);
        // 安装指引必须包含全部三个候选实现包
        $this->expectExceptionMessage('nyholm/psr7');
        $this->expectExceptionMessage('slim/psr7');
        $this->expectExceptionMessage('laminas/laminas-diactoros');
        $configuration->getDefinitions();
    }

    public function testAutoDetectsNyholmImplementation(): void
    {
        $psr17Factory = \Nyholm\Psr7\Factory\Psr17Factory::class;
        $configuration = $this->createConfiguration(
            static fn (string $className): bool => $psr17Factory === $className
        );

        $definitions = $configuration->getDefinitions();
        $this->assertSame([
            RequestFactoryInterface::class,
            ResponseFactoryInterface::class,
            StreamFactoryInterface::class,
            UriFactoryInterface::class,
            UploadedFileFactoryInterface::class,
            ServerRequestFactoryInterface::class,
        ], array_keys($definitions));
        foreach ($definitions as $definition) {
            $this->assertInstanceOf(Reference::class, $definition);
            $this->assertSame($psr17Factory, $definition->getTargetEntryName());
        }
    }

    public function testSpecificImplementationNotInstalledThrows(): void
    {
        putenv('WEB_HTTP_FACTORY=slim');
        $configuration = $this->createConfiguration(static fn (string $className): bool => false);

        $this->expectException(MissingPsr17ImplementationException::class);
        $this->expectExceptionMessage('slim/psr7');
        $configuration->getDefinitions();
    }

    public function testUnknownPreferredFactoryThrows(): void
    {
        putenv('WEB_HTTP_FACTORY=unknown-impl');
        $configuration = $this->createConfiguration(static fn (string $className): bool => true);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown PSR-7 factory 'unknown-impl'");
        $configuration->getDefinitions();
    }

    /**
     * 构造带受控 classExists 的配置实例（绕过真实安装环境）.
     */
    private function createConfiguration(\Closure $classExists): HttpMessageFactoryConfiguration
    {
        $configuration = new class($classExists) extends HttpMessageFactoryConfiguration {
            public function __construct(private readonly \Closure $classExists)
            {
            }

            protected function classExists(string $className): bool
            {
                return ($this->classExists)($className);
            }
        };
        $configuration->setConfig(Config::create());

        return $configuration;
    }
}
