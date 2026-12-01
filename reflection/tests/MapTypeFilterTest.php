<?php

declare(strict_types=1);

namespace kuiper\reflection;

use PHPUnit\Framework\TestCase;

class MapTypeFilterTest extends TestCase
{
    /**
     * 回归：MapType 无过滤器时 ReflectionType::isValid 直接返回 true，
     * array<string,int> 的值永不被校验.
     */
    public function testValidateMapValueTypes(): void
    {
        $type = ReflectionType::parse('array<string,int>');

        $this->assertTrue($type->isValid(['a' => 1, 'b' => 2]));
        $this->assertFalse($type->isValid(['a' => 'not-int']));
        $this->assertFalse($type->isValid(['a' => 1, 'b' => 'not-int']));
    }

    public function testValidateMapKeyTypes(): void
    {
        $type = ReflectionType::parse('array<string,int>');

        $this->assertFalse($type->isValid([0 => 1]));
    }

    public function testValidateNonArrayValue(): void
    {
        $type = ReflectionType::parse('array<string,int>');

        $this->assertFalse($type->isValid('not an array'));
        $this->assertFalse($type->isValid(123));
    }

    public function testValidateEmptyArray(): void
    {
        $type = ReflectionType::parse('array<string,int>');
        $this->assertTrue($type->isValid([]));
    }

    public function testSanitizeMapValues(): void
    {
        $type = ReflectionType::parse('array<string,int>');
        $result = $type->sanitize(['a' => '1', 'b' => '2']);

        $this->assertSame(['a' => 1, 'b' => 2], $result);
    }

    public function testSanitizeNonArrayThrows(): void
    {
        $type = ReflectionType::parse('array<string,int>');

        $this->expectException(\InvalidArgumentException::class);
        $type->sanitize('not an array');
    }
}
