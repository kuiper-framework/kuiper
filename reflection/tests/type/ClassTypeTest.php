<?php

declare(strict_types=1);

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\ClassType;
use PHPUnit\Framework\TestCase;

class ClassTypeTest extends TestCase
{
    public function testGetName(): void
    {
        $type = new ClassType('stdClass');
        $this->assertEquals('stdClass', $type->getName());
    }

    public function testIsClass(): void
    {
        $type = new ClassType('stdClass');
        $this->assertTrue($type->isClass());
    }

    public function testParseTypeString(): void
    {
        $type = ReflectionType::parse('stdClass');
        $this->assertInstanceOf(ClassType::class, $type);
    }

    public function testGetClassName(): void
    {
        $type = new ClassType('stdClass');
        $this->assertEquals('stdClass', $type->getName());
    }

    public function testValidateObjectOfCorrectClass(): void
    {
        $type = new ClassType('stdClass');
        $this->assertTrue($type->isValid(new \stdClass()));
    }

    public function testValidateObjectOfSubclass(): void
    {
        $type = new ClassType('stdClass');
        $obj = new class extends \stdClass {};
        $this->assertTrue($type->isValid($obj));
    }

    public function testValidateInvalidClass(): void
    {
        $type = new ClassType('stdClass');
        $this->assertFalse($type->isValid('DateTime'));
    }

    public function testValidateNullWhenAllowed(): void
    {
        $type = new ClassType('stdClass', true);
        $this->assertTrue($type->isValid(null));
    }

    public function testValidateNullWhenNotAllowed(): void
    {
        $type = new ClassType('stdClass');
        $this->assertFalse($type->isValid(null));
    }

    public function testWithClassName(): void
    {
        $type = new ClassType('DateTime');
        $this->assertEquals('DateTime', $type->getName());
    }

    public function testEquals(): void
    {
        $type1 = new ClassType('stdClass');
        $type2 = new ClassType('stdClass');
        $type3 = new ClassType('DateTime');

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }
}
