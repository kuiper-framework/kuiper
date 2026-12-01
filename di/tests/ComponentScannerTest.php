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

    public function testUserDefinitionOverridesScannedComponent(): void
    {
        // 此前框架在 build() 内把组件定义追加到用户定义之后并整体反转到
        // 链首，用户通过 addDefinitions() 显式注册的绑定被扫描结果静默覆盖
        ComponentCollection::clearInstance();
        $classLoader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
        $builder = new ContainerBuilder($classLoader, Config::create());
        $builder->componentScan([__NAMESPACE__ . '\\fixtures\\scan']);
        $builder->addDefinitions([FooInterface::class => \DI\create(\stdClass::class)]);
        $container = $builder->build();

        $this->assertInstanceOf(\stdClass::class, $container->get(FooInterface::class));
    }

    public function testExcludeNamespaceDoesNotMatchSiblingNamespacePrefix(): void
    {
        // 排除 kuiper\di\fixtures\sca 不能连带排除同前缀的
        // kuiper\di\fixtures\scan（裸前缀匹配的边界错误）
        $componentCollection = new ComponentCollection();
        $classLoader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
        $scanner = new ComponentScanner(
            classLoader: $classLoader,
            componentCollection: $componentCollection,
            namespacesToScan: [__NAMESPACE__ . '\\fixtures\\scan'],
            excludedNamespaces: [__NAMESPACE__ . '\\fixtures\\sca'],
        );
        $scanner->scan();

        $this->assertCount(1, $componentCollection->get(Configuration::class));
    }

    public function testExcludeNamespaceExcludesWholeNamespace(): void
    {
        $componentCollection = new ComponentCollection();
        $classLoader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
        $scanner = new ComponentScanner(
            classLoader: $classLoader,
            componentCollection: $componentCollection,
            namespacesToScan: [__NAMESPACE__ . '\\fixtures\\scan'],
            excludedNamespaces: [__NAMESPACE__ . '\\fixtures\\scan'],
        );
        $scanner->scan();

        $this->assertCount(0, $componentCollection->get(Configuration::class));
    }
}
