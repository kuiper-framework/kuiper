<?php

declare(strict_types=1);

namespace kuiper\di;


use kuiper\di\attribute\Configuration;
use kuiper\di\fixtures\scan\FooInterface;
use kuiper\helper\Config;
use kuiper\TestCase;

class ComponentScannerTest extends TestCase
{
    public function testScan(): void
    {
        $componentCollection = new ComponentCollection();
        $classLoader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
        $scanner = new ComponentScanner(
            classLoader: $classLoader,
            componentCollection: $componentCollection,
            namespacesToScan: [__NAMESPACE__ . '\\fixtures\\scan']
        );
        $scanner->scan();
        $components = $componentCollection->get(Configuration::class);
        $this->assertCount(1, $components);
    }

    public function testComponentDefinitionSource()
    {
        ComponentCollection::clearInstance();
        $classLoader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
        $builder = new ContainerBuilder($classLoader, Config::create());
        $builder->componentScan([__NAMESPACE__ . '\\fixtures\\scan']);
        $container = $builder->build();
        $obj = $container->get(FooInterface::class);
        $this->assertInstanceOf(\kuiper\di\fixtures\scan\Foo::class, $obj);
    }
}
