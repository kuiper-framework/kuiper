<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\analysis\AttributeMetadata;
use PHPUnit\Framework\TestCase;

/**
 * 属性元数据 toArray() → fromArray() 往返必须保持参数原样。
 *
 * 曾经的回归：fromArray() 把位置参数的 name=null 改写成 ''，并丢掉 class/constant 字段，
 * 缓存命中后 #[Component('别名')] 的别名丢失、#[ErrorHandler(X::class)] 构造失败。
 */
class AttributeMetadataRoundTripTest extends TestCase
{
    public function testPositionalArgumentSurvivesRoundTrip(): void
    {
        $metadata = new AttributeMetadata(\kuiper\di\attribute\Component::class, [
            ['value' => 'my-alias', 'type' => 'scalar', 'name' => null],
        ]);

        $restored = AttributeMetadata::fromArray($metadata->toArray());

        $this->assertSame('my-alias', $restored->newInstance()->value);
    }

    public function testNamedArgumentSurvivesRoundTrip(): void
    {
        $metadata = new AttributeMetadata(\kuiper\web\attribute\ErrorHandler::class, [
            ['type' => 'class_constant', 'class' => \RuntimeException::class, 'constant' => 'class', 'name' => 'exceptions'],
        ]);

        $restored = AttributeMetadata::fromArray($metadata->toArray());

        $this->assertSame([\RuntimeException::class], $restored->newInstance()->getExceptions());
    }

    public function testClassConstantArgumentSurvivesRoundTrip(): void
    {
        $metadata = new AttributeMetadata(\kuiper\web\attribute\ErrorHandler::class, [
            ['type' => 'class_constant', 'class' => \RuntimeException::class, 'constant' => 'class', 'name' => null],
        ]);

        $restored = AttributeMetadata::fromArray($metadata->toArray());

        $this->assertSame([\RuntimeException::class], $restored->newInstance()->getExceptions());
    }

    public function testMalformedArgumentsAreDropped(): void
    {
        $restored = AttributeMetadata::fromArray(['name' => \kuiper\di\attribute\Component::class, 'arguments' => ['not-an-array', ['value' => 1]]]);

        $this->assertSame([], $restored->getArguments());
    }
}
