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

namespace kuiper\db\tests\converter;

use kuiper\db\converter\AttributeConverterRegistry;
use kuiper\db\converter\BoolConverter;
use kuiper\db\converter\DateConverter;
use kuiper\db\converter\DateTimeConverter;
use kuiper\db\converter\JoinerConverter;
use kuiper\db\converter\JsonConverter;
use kuiper\db\converter\PhpEnumConverter;
use kuiper\db\converter\PrimitiveConverter;
use kuiper\db\DateTimeFactory;
use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

/**
 * 转换器注册表：默认注册基础类型与 JSON/Joiner 转换器，可按名称覆盖.
 */
class AttributeConverterRegistryTest extends TestCase
{
    public function testDefaultRegistryContainsBoolConverter(): void
    {
        $registry = AttributeConverterRegistry::createDefault();

        $this->assertInstanceOf(BoolConverter::class, $registry->get('bool'));
    }

    public function testDefaultRegistryContainsPrimitiveConverters(): void
    {
        $registry = AttributeConverterRegistry::createDefault();

        foreach (['int', 'string', 'float'] as $typeName) {
            $this->assertInstanceOf(
                PrimitiveConverter::class,
                $registry->get(ReflectionType::parse($typeName)->getName()),
                "converter for $typeName should be registered"
            );
        }
    }

    /**
     * 键空间统一：类名键也要注册，#[Convert(PrimitiveConverter::class)] 不再抛 is not registered.
     */
    public function testDefaultRegistryContainsPrimitiveConverterClassKey(): void
    {
        $registry = AttributeConverterRegistry::createDefault();

        $this->assertInstanceOf(PrimitiveConverter::class, $registry->get(PrimitiveConverter::class));
    }

    public function testDefaultRegistryContainsJsonAndJoinerConverters(): void
    {
        $registry = AttributeConverterRegistry::createDefault();

        $this->assertInstanceOf(JsonConverter::class, $registry->get(JsonConverter::class));
        $this->assertInstanceOf(JoinerConverter::class, $registry->get(JoinerConverter::class));
    }

    public function testDefaultRegistryRegistersClassNamesForTypelessConverters(): void
    {
        // 原实现只有 JsonConverter::class 可作为 #[Convert(...)] 标注使用，
        // 其它内置转换器（如 BoolConverter::class）会抛 "is not registered"
        $registry = AttributeConverterRegistry::createDefault();

        $this->assertInstanceOf(BoolConverter::class, $registry->get(BoolConverter::class));
    }

    public function testDefaultRegistryContainsEnumConverter(): void
    {
        $registry = AttributeConverterRegistry::createDefault();

        $this->assertInstanceOf(PhpEnumConverter::class, $registry->get(\UnitEnum::class));
    }

    public function testDefaultRegistryWithDateTimeFactoryRegistersDateConverters(): void
    {
        // 日期转换器原本散落在 DbConfiguration 注册，独立调用 createDefault() 拿不到默认全集
        $registry = AttributeConverterRegistry::createDefault(new DateTimeFactory());

        $this->assertInstanceOf(DateTimeConverter::class, $registry->get(\DateTimeInterface::class));
        $this->assertInstanceOf(DateTimeConverter::class, $registry->get(DateTimeConverter::class));
        $this->assertInstanceOf(DateConverter::class, $registry->get(DateConverter::class));
    }

    public function testUnknownConverterReturnsNull(): void
    {
        $registry = AttributeConverterRegistry::createDefault();

        $this->assertNull($registry->get('kuiper\\db\\converter\\NotRegistered'));
    }

    public function testRegisterAddsConverter(): void
    {
        $registry = new AttributeConverterRegistry();
        $converter = new BoolConverter();

        $registry->register('my_bool', $converter);

        $this->assertSame($converter, $registry->get('my_bool'));
    }

    public function testRegisterOverridesPreviousConverter(): void
    {
        $registry = AttributeConverterRegistry::createDefault();
        $converter = new BoolConverter();

        $registry->register('bool', $converter);

        $this->assertSame($converter, $registry->get('bool'));
    }
}
