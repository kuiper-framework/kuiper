<?php

namespace kuiper\di;

use Composer\Autoload\ClassLoader;
use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class ContainerRegistryTest extends TestCase
{
    protected function tearDown(): void
    {
        ContainerRegistry::clear();
        parent::tearDown();
    }

    public function testBuildRegistersContainer(): void
    {
        $builder = new ContainerBuilder($this->createMock(ClassLoader::class), Config::create([]));
        $container = $builder->build();

        $this->assertSame($container, ContainerRegistry::get());
    }

    public function testSetAndClear(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        ContainerRegistry::set($container);

        $this->assertSame($container, ContainerRegistry::get());

        ContainerRegistry::clear();
        $this->assertNull(ContainerRegistry::get());
    }
}
