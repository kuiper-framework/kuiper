<?php

declare(strict_types=1);

namespace kuiper\serializer;

use PHPUnit\Framework\TestCase;

class IterableDocBlockFixture
{
    /**
     * @param iterable<string> $tags
     * @param iterable<string, int> $scores
     */
    public function __construct(
        public readonly array $tags = [],
        public readonly array $scores = [],
    ) {
    }
}

/**
 * iterable<T> / iterable<K,V> 必须映射为可反序列化的 ArrayType/MapType.
 *
 * 原实现 iterable<1参> 落到不携带元素类型的 IterableType，而
 * Serializer::toType 没有 IterableType 分支——@param iterable<string> 的
 * denormalize 端到端必抛；iterable<K,V> 又落到 MixedType，与
 * isSpecificArrayType「iterable<...> 是比 array 更具体的元素类型」的口径
 * 矛盾。解析器映射收敛后两者口径一致.
 */
class IterableDocBlockDenormalizeTest extends TestCase
{
    private Serializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new Serializer();
    }

    public function testDenormalizeIterableOfString(): void
    {
        /** @var IterableDocBlockFixture $object */
        $object = $this->serializer->denormalize(
            ['tags' => ['a', 'b']],
            IterableDocBlockFixture::class
        );

        $this->assertSame(['a', 'b'], $object->tags);
    }

    public function testDenormalizeIterableOfKeyValue(): void
    {
        /** @var IterableDocBlockFixture $object */
        $object = $this->serializer->denormalize(
            ['scores' => ['math' => 95, 'art' => 88]],
            IterableDocBlockFixture::class
        );

        $this->assertSame(['math' => 95, 'art' => 88], $object->scores);
    }

    public function testNormalizeIterablePropertiesRoundTrips(): void
    {
        $object = new IterableDocBlockFixture(['x'], ['y' => 1]);

        $data = $this->serializer->normalize($object);

        $this->assertSame(['tags' => ['x'], 'scores' => ['y' => 1]], $data);
    }

    public function testElementTypeIsStillValidated(): void
    {
        $this->expectException(\kuiper\serializer\exception\TypeException::class);

        $this->serializer->denormalize(
            ['tags' => [new \stdClass()]],
            IterableDocBlockFixture::class
        );
    }
}
