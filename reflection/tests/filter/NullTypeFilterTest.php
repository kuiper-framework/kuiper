<?php

declare(strict_types=1);

namespace kuiper\reflection\filter;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class NullTypeFilterTest extends TestCase
{
    public function testValidateNull(): void
    {
        $type = ReflectionType::parse('null');
        $this->assertTrue($type->isValid(null));
    }

    public function testValidateNonNullReturnsFalse(): void
    {
        $type = ReflectionType::parse('null');
        // 非 null 值返回 false
        $this->assertFalse($type->isValid('not null'));
    }

    public function testSanitizeAlwaysReturnsNull(): void
    {
        $type = ReflectionType::parse('null');
        $this->assertNull($type->sanitize(null));
    }

    public function testSanitizeNonNullReturnsNull(): void
    {
        $type = ReflectionType::parse('null');
        // 非 null 值被转换为 null
        $this->assertNull($type->sanitize('not null'));
    }
}
