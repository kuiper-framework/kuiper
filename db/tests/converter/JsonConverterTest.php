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

use kuiper\db\converter\JsonConverter;
use kuiper\db\metadata\ColumnInterface;
use PHPUnit\Framework\TestCase;

/**
 * JSON 列：数组/对象以 JSON 文本存放，读回时默认还原为关联数组.
 */
class JsonConverterTest extends TestCase
{
    public function testArrayIsEncodedAsJson(): void
    {
        $converter = new JsonConverter();

        $this->assertSame('{"a":1}', $converter->convertToDatabaseColumn(['a' => 1], $this->createColumn()));
    }

    public function testScalarIsEncodedAsJson(): void
    {
        $converter = new JsonConverter();

        $this->assertSame('1', $converter->convertToDatabaseColumn(1, $this->createColumn()));
    }

    public function testUnicodeAndSlashAreNotEscaped(): void
    {
        $converter = new JsonConverter();

        $this->assertSame('{"u":"中文","s":"a/b"}', $converter->convertToDatabaseColumn(
            ['u' => '中文', 's' => 'a/b'],
            $this->createColumn()
        ));
    }

    public function testUnencodableValueBecomesNull(): void
    {
        $converter = new JsonConverter();

        // 非法 UTF-8 字节会让 json_encode 返回 false
        $this->assertNull($converter->convertToDatabaseColumn("\xB1\x31", $this->createColumn()));
    }

    public function testJsonIsDecodedToAssociativeArray(): void
    {
        $converter = new JsonConverter();

        $this->assertSame(['a' => 1], $converter->convertToEntityAttribute('{"a":1}', $this->createColumn()));
    }

    public function testJsonIsDecodedToObjectWhenAssocIsDisabled(): void
    {
        $converter = new JsonConverter(false);

        $value = $converter->convertToEntityAttribute('{"a":1}', $this->createColumn());

        $this->assertInstanceOf(\stdClass::class, $value);
        $this->assertSame(1, $value->a);
    }

    public function testNonStringDatabaseValueBecomesNull(): void
    {
        $converter = new JsonConverter();

        $this->assertNull($converter->convertToEntityAttribute(null, $this->createColumn()));
        $this->assertNull($converter->convertToEntityAttribute(1, $this->createColumn()));
    }

    public function testInvalidJsonBecomesNull(): void
    {
        $converter = new JsonConverter();

        $this->assertNull($converter->convertToEntityAttribute('{not json', $this->createColumn()));
    }

    private function createColumn(): ColumnInterface
    {
        return $this->createStub(ColumnInterface::class);
    }
}
