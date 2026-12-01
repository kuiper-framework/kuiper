<?php

declare(strict_types=1);

namespace kuiper\serializer\normalizer;

use kuiper\serializer\exception\UnexpectedValueException;
use kuiper\serializer\fixtures\IntBackedPriority;
use kuiper\serializer\fixtures\StringBackedStatus;
use kuiper\serializer\fixtures\TestEnum;
use PHPUnit\Framework\TestCase;

class PhpEnumNormalizerTest extends TestCase
{
    private PhpEnumNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new PhpEnumNormalizer();
    }

    public function testNormalizeEnum(): void
    {
        $this->assertSame('Active', $this->normalizer->normalize(StringBackedStatus::Active));
        $this->assertSame('A', $this->normalizer->normalize(TestEnum::A));
    }

    public function testNormalizeNonEnumThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->normalizer->normalize('not-an-enum');
    }

    public function testDenormalizeStringBackedEnum(): void
    {
        $this->assertSame(StringBackedStatus::Active, $this->normalizer->denormalize('active', StringBackedStatus::class));
    }

    public function testDenormalizeIntBackedEnum(): void
    {
        $this->assertSame(IntBackedPriority::High, $this->normalizer->denormalize(10, IntBackedPriority::class));
    }

    public function testDenormalizePureEnumByName(): void
    {
        $this->assertSame(TestEnum::B, $this->normalizer->denormalize('B', TestEnum::class));
    }

    /**
     * 回归：非法输入曾静默返回 null，非可空属性被置 null 后 TypeError 远离根因.
     */
    public function testDenormalizeUnknownCaseThrows(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Unknown enum case "unknown" for '.StringBackedStatus::class);
        $this->normalizer->denormalize('unknown', StringBackedStatus::class);
    }

    /**
     * 纯枚举的未知名称此前先抛 EnumHelper 的全局 InvalidArgumentException
     * （EnumHelper::tryFrom 对非 backed 枚举抛「is not backed」），
     * 与本类声明的 UnexpectedValueException 不符.
     */
    public function testDenormalizeUnknownCaseOfPureEnumThrowsUnexpectedValue(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Unknown enum case "unknown" for '.TestEnum::class);
        $this->normalizer->denormalize('unknown', TestEnum::class);
    }

    public function testDenormalizeUnsupportedTypeThrows(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->normalizer->denormalize(1.5, StringBackedStatus::class);
    }

    public function testDenormalizeNullThrows(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->normalizer->denormalize(null, StringBackedStatus::class);
    }

    public function testDenormalizeArrayThrows(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->normalizer->denormalize(['active'], StringBackedStatus::class);
    }
}
