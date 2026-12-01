<?php

declare(strict_types=1);

namespace kuiper\serializer\compiler;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class CompiledTypeValidatorTest extends TestCase
{
    private CompiledTypeValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new CompiledTypeValidator(new TypeValidationCodeGenerator());
    }

    /**
     * 回归：类在首位的联合类型曾触发白名单误杀
     * （RuntimeException: Generated code contains unsafe patterns）.
     */
    public function testValidateUnionTypeWithClassFirst(): void
    {
        $type = ReflectionType::parse(\DateTime::class.'|'.\ArrayObject::class);

        $this->assertTrue($this->validator->validate($type, new \DateTime()));
        $this->assertTrue($this->validator->validate($type, new \ArrayObject()));
        $this->assertFalse($this->validator->validate($type, 'string'));
    }

    public function testValidateMixedUnionTypeWithClassFirst(): void
    {
        $type = ReflectionType::parse(\DateTime::class.'|int');

        $this->assertTrue($this->validator->validate($type, new \DateTime()));
        $this->assertTrue($this->validator->validate($type, 42));
        $this->assertFalse($this->validator->validate($type, 'not-an-int'));
    }

    public function testValidateMapTypeChecksKeyAndValue(): void
    {
        $type = ReflectionType::parse('array<string,int>');

        $this->assertTrue($this->validator->validate($type, ['a' => 1, 'b' => 2]));
        $this->assertFalse($this->validator->validate($type, ['a' => 'not-int']));
        $this->assertFalse($this->validator->validate($type, 'not-array'));
    }

    /**
     * 含 null 的联合类型此前恒真（null 没有分支，落到兜底 true），
     * 任何值都通过验证.
     */
    public function testValidateUnionTypeWithNull(): void
    {
        $type = ReflectionType::parse('int|string|null');

        $this->assertTrue($this->validator->validate($type, 42));
        $this->assertTrue($this->validator->validate($type, 'text'));
        $this->assertTrue($this->validator->validate($type, null));
        $this->assertFalse($this->validator->validate($type, ['x']));
    }

    public function testValidateScalarAndArray(): void
    {
        $this->assertTrue($this->validator->validate(ReflectionType::parse('int'), 42));
        $this->assertTrue($this->validator->validate(ReflectionType::parse('int'), '42'));
        $this->assertFalse($this->validator->validate(ReflectionType::parse('int'), 'abc'));
        $this->assertTrue($this->validator->validate(ReflectionType::parse('int[]'), [1, 2]));
        $this->assertFalse($this->validator->validate(ReflectionType::parse('int[]'), ['a']));
    }

    /**
     * 缓存键曾用 str_replace('\\', '_')，A\B_C 与 A_B\C 会碰撞成同一键.
     */
    public function testCacheKeysDoNotCollide(): void
    {
        $typeA = ReflectionType::parse('int');
        $typeB = ReflectionType::parse('string');

        $this->assertTrue($this->validator->validate($typeA, 1));
        $this->assertTrue($this->validator->validate($typeB, 'x'));

        $prop = new \ReflectionProperty(CompiledTypeValidator::class, 'compiledValidators');
        $keys = array_keys($prop->getValue($this->validator));

        $this->assertCount(2, $keys, '不同类型名应产生不同缓存键');
        $this->assertSame([hash('sha256', 'int'), hash('sha256', 'string')], $keys);
    }
}
