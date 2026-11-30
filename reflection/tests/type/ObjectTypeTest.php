<?php
declare(strict_types=1);
namespace kuiper\reflection\type;
use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\ObjectType;
use PHPUnit\Framework\TestCase;
class ObjectTypeTest extends TestCase
{
    public function testGetName(): void { $this->assertEquals('object', (new ObjectType())->getName()); }
    public function testParseTypeString(): void { $this->assertInstanceOf(ObjectType::class, ReflectionType::parse('object')); }
    public function testValidateObject(): void { $this->assertTrue((new ObjectType())->isValid(new \stdClass())); }
    public function testValidateAnonymousObject(): void { $this->assertTrue((new ObjectType())->isValid(new class {})); }
    public function testValidateInvalidValue(): void { $this->assertFalse((new ObjectType())->isValid('string')); }
    public function testEquals(): void { $this->assertTrue((new ObjectType())->equals(new ObjectType())); }
}
