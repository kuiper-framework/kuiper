<?php

declare(strict_types=1);

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\ResourceType;
use PHPUnit\Framework\TestCase;

class ResourceTypeTest extends TestCase
{
    public function testGetName(): void
    {
        $type = new ResourceType();
        $this->assertEquals('resource', $type->getName());
    }

    public function testParseTypeString(): void
    {
        $type = ReflectionType::parse('resource');
        $this->assertInstanceOf(ResourceType::class, $type);
    }

    public function testDisplayName(): void
    {
        $type = new ResourceType();
        $this->assertEquals('resource', (string) $type);
    }

    public function testValidateResource(): void
    {
        $type = new ResourceType();
        $handle = fopen('php://memory', 'r');
        try {
            $this->assertTrue($type->isValid($handle));
        } finally {
            fclose($handle);
        }
    }

    public function testValidateClosedResource(): void
    {
        $type = new ResourceType();
        $handle = fopen('php://memory', 'r');
        fclose($handle);
        // 已关闭的资源类型为 'resource (closed)'，不是 'resource'
        $this->assertSame('resource (closed)', \gettype($handle));
        $this->assertFalse($type->isValid($handle));
    }

    public function testValidateInvalidValue(): void
    {
        $type = new ResourceType();
        $this->assertFalse($type->isValid('string'));
        $this->assertFalse($type->isValid(123));
        $this->assertFalse($type->isValid([]));
        $this->assertFalse($type->isValid(null));
    }

    public function testEquals(): void
    {
        $type1 = new ResourceType();
        $type2 = new ResourceType();
        $type3 = ReflectionType::parse('string');

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }
}
