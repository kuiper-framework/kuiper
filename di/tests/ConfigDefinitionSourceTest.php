<?php

declare(strict_types=1);

namespace kuiper\di\tests;

use DI\Definition\ValueDefinition;
use kuiper\di\ConfigDefinitionSource;
use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;

class ConfigDefinitionSourceTest extends TestCase
{
    public function testGetDefinitionWithExistingConfig(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test-app',
                'debug' => true,
            ],
        ]);

        $source = new ConfigDefinitionSource($config);
        $definition = $source->getDefinition('application.name');

        $this->assertInstanceOf(ValueDefinition::class, $definition);
        $this->assertSame('test-app', $definition->getValue());
    }

    public function testGetDefinitionWithNullConfig(): void
    {
        $config = Config::create([
            'application' => [
                'name' => null,
            ],
        ]);

        $source = new ConfigDefinitionSource($config);
        $definition = $source->getDefinition('application.name');

        $this->assertInstanceOf(ValueDefinition::class, $definition);
        $this->assertNull($definition->getValue());
    }

    public function testGetDefinitionWithPrefix(): void
    {
        $config = Config::create([
            'application' => [
                'timeout' => 30,
            ],
        ]);

        $source = new ConfigDefinitionSource($config);
        $definition = $source->getDefinition('application.timeout');

        $this->assertInstanceOf(ValueDefinition::class, $definition);
        $this->assertSame(30, $definition->getValue());
    }

    public function testGetDefinitionWithoutPrefix(): void
    {
        $config = Config::create([
            'other' => [
                'value' => 'test',
            ],
        ]);

        $source = new ConfigDefinitionSource($config);
        $definition = $source->getDefinition('other.value');

        // 值存在但不是以 'application.' 开头，但由于值不为 null，仍返回 ValueDefinition
        $this->assertInstanceOf(ValueDefinition::class, $definition);
        $this->assertSame('test', $definition->getValue());
    }

    public function testGetDefinitionReturnsNullForNonMatching(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
            ],
        ]);

        $source = new ConfigDefinitionSource($config);
        $definition = $source->getDefinition('nonexistent.key');

        $this->assertNull($definition);
    }

    public function testGetDefinitionWithValueWithPrefix(): void
    {
        $config = Config::create([
            'application' => [
                'host' => 'localhost',
            ],
        ]);

        $source = new ConfigDefinitionSource($config);
        $definition = $source->getDefinition('application.host');

        $this->assertInstanceOf(ValueDefinition::class, $definition);
        $this->assertSame('localhost', $definition->getValue());
    }

    public function testGetDefinitionsReturnsEmptyArray(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
            ],
        ]);

        $source = new ConfigDefinitionSource($config);
        $definitions = $source->getDefinitions();

        $this->assertIsArray($definitions);
        $this->assertEmpty($definitions);
    }

    public function testCustomPrefix(): void
    {
        $config = Config::create([
            'custom' => [
                'key' => 'value',
            ],
        ]);

        $source = new ConfigDefinitionSource($config, 'custom.');
        $definition = $source->getDefinition('custom.key');

        $this->assertInstanceOf(ValueDefinition::class, $definition);
        $this->assertSame('value', $definition->getValue());
    }

    public function testGetDefinitionWithEmptyConfig(): void
    {
        $config = Config::create([]);
        $source = new ConfigDefinitionSource($config);

        $definition = $source->getDefinition('application.name');

        $this->assertInstanceOf(ValueDefinition::class, $definition);
        $this->assertNull($definition->getValue());
    }

    public function testGetDefinitionWithBooleanFalse(): void
    {
        $config = Config::create([
            'application' => [
                'debug' => false,
            ],
        ]);

        $source = new ConfigDefinitionSource($config);
        $definition = $source->getDefinition('application.debug');

        $this->assertInstanceOf(ValueDefinition::class, $definition);
        $this->assertFalse($definition->getValue());
    }

    public function testGetDefinitionWithZeroValue(): void
    {
        $config = Config::create([
            'application' => [
                'count' => 0,
            ],
        ]);

        $source = new ConfigDefinitionSource($config);
        $definition = $source->getDefinition('application.count');

        $this->assertInstanceOf(ValueDefinition::class, $definition);
        $this->assertSame(0, $definition->getValue());
    }

    public function testGetDefinitionWithEmptyString(): void
    {
        $config = Config::create([
            'application' => [
                'path' => '',
            ],
        ]);

        $source = new ConfigDefinitionSource($config);
        $definition = $source->getDefinition('application.path');

        $this->assertInstanceOf(ValueDefinition::class, $definition);
        $this->assertSame('', $definition->getValue());
    }

    public function testGetDefinitionWithNestedArray(): void
    {
        $config = Config::create([
            'application' => [
                'database' => [
                    'host' => 'localhost',
                    'port' => 3306,
                ],
            ],
        ]);

        $source = new ConfigDefinitionSource($config);
        $definition = $source->getDefinition('application.database');

        $this->assertInstanceOf(ValueDefinition::class, $definition);
        $this->assertSame([
            'host' => 'localhost',
            'port' => 3306,
        ], $definition->getValue());
    }
}
