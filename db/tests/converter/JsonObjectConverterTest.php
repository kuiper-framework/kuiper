<?php

declare(strict_types=1);

namespace kuiper\db\converter;

use kuiper\db\metadata\ColumnInterface;
use kuiper\reflection\ReflectionType;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;

class JsonObjectConverterFixture
{
    public string $name = 'foo';

    public int $age = 30;
}

/**
 * JSON 对象列：对象属性必须整体序列化为 JSON，读取时按列类型还原为对象。
 */
class JsonObjectConverterTest extends TestCase
{
    private JsonObjectConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new JsonObjectConverter(new Serializer());
    }

    public function testObjectAttributeIsSerializedAsJson(): void
    {
        $json = $this->converter->convertToDatabaseColumn(new JsonObjectConverterFixture(), $this->createColumn());

        $this->assertSame('{"name":"foo","age":30}', $json);
    }

    public function testDatabaseValueIsRestoredAsTypedObject(): void
    {
        $value = $this->converter->convertToEntityAttribute('{"name":"bar","age":1}', $this->createColumn());

        $this->assertInstanceOf(JsonObjectConverterFixture::class, $value);
        $this->assertSame('bar', $value->name);
        $this->assertSame(1, $value->age);
    }

    public function testNonStringDatabaseValueBecomesNull(): void
    {
        $this->assertNull($this->converter->convertToEntityAttribute(null, $this->createColumn()));
    }

    private function createColumn(): ColumnInterface
    {
        $column = $this->createStub(ColumnInterface::class);
        $column->method('getType')->willReturn(ReflectionType::parse(JsonObjectConverterFixture::class));

        return $column;
    }
}
