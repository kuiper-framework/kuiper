<?php

declare(strict_types=1);

namespace kuiper\reflection;

use Composer\Autoload\ClassLoader;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;

class ReflectionConfigurationTest extends TestCase
{
    public function testReflectionConfiguration(): void
    {
        $classLoader = $this->createMock(ClassLoader::class);
        $config = Config::create([]);

        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new ReflectionConfiguration());

        $container = $builder->build();

        // 测试 ReflectionDocBlockFactoryInterface 是否正确绑定
        $factory = $container->get(ReflectionDocBlockFactoryInterface::class);
        $this->assertInstanceOf(ReflectionDocBlockFactory::class, $factory);

        // 测试一些基本功能
        $this->assertNotNull($factory);
    }
}