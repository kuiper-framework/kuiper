<?php

declare(strict_types=1);

namespace kuiper\reflection\filter;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class ResourceTypeFilterTest extends TestCase
{
    public function testValidateResource(): void
    {
        $type = ReflectionType::parse('resource');
        $handle = fopen('php://memory', 'r');
        try {
            $this->assertTrue($type->isValid($handle));
        } finally {
            fclose($handle);
        }
    }

    public function testValidateClosedResource(): void
    {
        $type = ReflectionType::parse('resource');
        $handle = fopen('php://memory', 'r');
        fclose($handle);
        // 已关闭的资源类型为 'resource (closed)'，不是 'resource'
        $this->assertFalse($type->isValid($handle));
    }

    public function testValidateInvalidValue(): void
    {
        $type = ReflectionType::parse('resource');
        $this->assertFalse($type->isValid('not a resource'));
        $this->assertFalse($type->isValid(123));
        $this->assertFalse($type->isValid([]));
        $this->assertFalse($type->isValid(new \stdClass()));
    }

    public function testSanitizeReturnsSame(): void
    {
        $type = ReflectionType::parse('resource');
        $handle = fopen('php://memory', 'r');
        try {
            $this->assertSame($handle, $type->sanitize($handle));
        } finally {
            fclose($handle);
        }
    }

    public function testSanitizeInvalidValueReturnsSame(): void
    {
        $type = ReflectionType::parse('resource');
        // 无效值原样返回
        $this->assertSame('not a resource', $type->sanitize('not a resource'));
    }

    public function testValidateNullableResource(): void
    {
        $type = ReflectionType::parse('?resource');
        $this->assertTrue($type->isValid(null));
        $handle = fopen('php://memory', 'r');
        try {
            $this->assertTrue($type->isValid($handle));
        } finally {
            fclose($handle);
        }
    }

    public function testSanitizeNullableResource(): void
    {
        $type = ReflectionType::parse('?resource');
        $this->assertNull($type->sanitize(null));
        $handle = fopen('php://memory', 'r');
        try {
            $this->assertSame($handle, $type->sanitize($handle));
        } finally {
            fclose($handle);
        }
    }
}
