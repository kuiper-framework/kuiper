<?php

declare(strict_types=1);

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\CompositeType;
use PHPUnit\Framework\TestCase;

class CompositeTypeTest extends TestCase
{
    public function testCreateWithTwoTypes(): void
    {
        $type = CompositeType::create([
            ReflectionType::parse('string'),
            ReflectionType::parse('int'),
        ]);

        $this->assertInstanceOf(CompositeType::class, $type);
        $this->assertTrue($type->isComposite());
    }

    public function testCreateDeduplicatesTypes(): void
    {
        $stringType = ReflectionType::parse('string');
        $intType = ReflectionType::parse('int');

        $type = CompositeType::create([$stringType, $intType, $stringType]);

        $this->assertCount(2, $type->getTypes());
    }

    public function testGetName(): void
    {
        $type = CompositeType::create([
            ReflectionType::parse('string'),
            ReflectionType::parse('int'),
        ]);

        $this->assertEquals('string|int', $type->getName());
    }

    public function testIsComposite(): void
    {
        $type = CompositeType::create([
            ReflectionType::parse('string'),
            ReflectionType::parse('int'),
        ]);
        $this->assertTrue($type->isComposite());
    }

    public function testGetTypes(): void
    {
        $stringType = ReflectionType::parse('string');
        $intType = ReflectionType::parse('int');

        $type = CompositeType::create([$stringType, $intType]);

        $types = $type->getTypes();
        $this->assertCount(2, $types);
        $this->assertContains($stringType, $types);
        $this->assertContains($intType, $types);
    }

    public function testValidateAnyType(): void
    {
        $type = CompositeType::create([
            ReflectionType::parse('string'),
            ReflectionType::parse('int'),
        ]);

        // CompositeType 任意一个类型有效即为有效
        $this->assertTrue($type->isValid('hello'));
        $this->assertTrue($type->isValid(123));
        $this->assertTrue($type->isValid(true));  // true 可以转换为 int (1)
        $this->assertFalse($type->isValid(null)); // null 不能转换为 string 或 int
    }

    public function testSanitizeFirstValidType(): void
    {
        $type = CompositeType::create([
            ReflectionType::parse('string'),
            ReflectionType::parse('int'),
        ]);

        $this->assertEquals('123', $type->sanitize(123));
    }

    public function testCreateWithSingleType(): void
    {
        $type = CompositeType::create([ReflectionType::parse('string')]);

        // 单个类型返回原类型，不是 CompositeType
        $this->assertInstanceOf(\kuiper\reflection\type\StringType::class, $type);
        $this->assertFalse($type->isComposite());
    }

    public function testEquals(): void
    {
        $type1 = CompositeType::create([
            ReflectionType::parse('string'),
            ReflectionType::parse('int'),
        ]);

        $type2 = CompositeType::create([
            ReflectionType::parse('int'),
            ReflectionType::parse('string'),
        ]);

        $type3 = CompositeType::create([
            ReflectionType::parse('string'),
            ReflectionType::parse('bool'),
        ]);

        // 顺序不同，不相等
        $this->assertFalse($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }
}
