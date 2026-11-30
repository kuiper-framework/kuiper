<?php

declare(strict_types=1);

namespace kuiper\serializer;

use kuiper\reflection\ReflectionType;
use kuiper\serializer\normalizer\DateTimeNormalizer;
use PHPUnit\Framework\TestCase;

class TypeConvergenceDto
{
    public string $name = '';
}

/**
 * PHPStan 类型收敛过程中引入的回归用例.
 *
 * 覆盖：fromJson 接受类型对象，类型对象不能再被替换成空串类型。
 */
class SerializerTypeConvergenceTest extends TestCase
{
    private Serializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new Serializer(
            null,
            [\DateTimeInterface::class => new DateTimeNormalizer()],
        );
    }

    public function testFromJsonAcceptsReflectionTypeObject(): void
    {
        $result = $this->serializer->fromJson('{"name":"foo"}', ReflectionType::parse(TypeConvergenceDto::class));

        $this->assertInstanceOf(TypeConvergenceDto::class, $result);
        $this->assertSame('foo', $result->name);
    }

    public function testTypeObjectBehavesLikeClassName(): void
    {
        $json = '{"name":"foo"}';

        $fromObject = $this->serializer->fromJson($json, ReflectionType::parse(TypeConvergenceDto::class));
        $fromString = $this->serializer->fromJson($json, TypeConvergenceDto::class);

        $this->assertEquals($fromString, $fromObject);
    }

    public function testFromJsonAcceptsPlainObjectAsType(): void
    {
        $result = $this->serializer->fromJson('{"name":"foo"}', new TypeConvergenceDto());

        $this->assertInstanceOf(TypeConvergenceDto::class, $result);
        $this->assertSame('foo', $result->name);
    }

    public function testFromJsonRejectsEmptyStringType(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->serializer->fromJson('{"a":1}', '');
    }

    public function testDateTimeTypeObjectDenormalizes(): void
    {
        $result = $this->serializer->fromJson('"2024-01-02T03:04:05+08:00"', ReflectionType::parse('DateTime'));

        $this->assertInstanceOf(\DateTime::class, $result);
        $this->assertSame('2024-01-02 03:04:05', $result->format('Y-m-d H:i:s'));
    }
}
