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
use kuiper\db\converter\JsonConverter;
use kuiper\db\converter\JoinerConverter;
use kuiper\db\converter\PrimitiveConverter;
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

    public function testDefaultRegistryContainsJsonAndJoinerConverters(): void
    {
        $registry = AttributeConverterRegistry::createDefault();

        $this->assertInstanceOf(JsonConverter::class, $registry->get(JsonConverter::class));
        $this->assertInstanceOf(JoinerConverter::class, $registry->get(JoinerConverter::class));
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
