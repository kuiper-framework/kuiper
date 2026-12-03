<?php

namespace kuiper\di;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\TestCase;
use kuiper\helper\Config;

use kuiper\di\fixtures\Bar;
use kuiper\di\fixtures\BeanConfiguration;

class ConfigurationTest extends TestCase
{
    private function createBuilder(): ContainerBuilder
    {
        $classLoader = $this->createMock(ClassLoader::class);
        $config = Config::create([]);

        return new ContainerBuilder($classLoader, $config);
    }

    public function testBeanConfiguration(): void
    {
        $builder = $this->createBuilder();
        $builder->addConfiguration(new BeanConfiguration());
        $container = $builder->build();
        $bar = $container->get(Bar::class);
        // var_export($bar);
        $this->assertInstanceOf(Bar::class, $bar);
        $this->assertEquals('bar', $bar->name);
    }

    public function testInject(): void
    {
        $builder = $this->createBuilder();
        $builder->addConfiguration(new BeanConfiguration());
        $container = $builder->build();
        $bar = $container->get('foo');
        // var_export($bar);
        $this->assertInstanceOf(Bar::class, $bar);
        $this->assertEquals('other', $bar->name);
    }
}