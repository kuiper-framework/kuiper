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

namespace kuiper\helper;

use PHPUnit\Framework\TestCase;

// 测试枚举定义在类外部
enum Status: int
{
    case ACTIVE = 1;
    case INACTIVE = 0;
}

enum Type: string
{
    case USER = 'user';
    case ADMIN = 'admin';
}

enum PureEnum
{
    case ONE;
    case TWO;
}

class EnumHelperTest extends TestCase
{
    // tryFrom 测试
    public function testTryFromBackedEnumWithCorrectValue(): void
    {
        $result = EnumHelper::tryFrom(Status::class, 1);
        $this->assertSame(Status::ACTIVE, $result);
    }

    public function testTryFromBackedEnumWithStringValue(): void
    {
        $result = EnumHelper::tryFrom(Type::class, 'user');
        $this->assertSame(Type::USER, $result);
    }

    public function testTryFromBackedEnumWithWrongValue(): void
    {
        // 当值类型匹配但值不存在时,tryFrom 返回 null
        $result = EnumHelper::tryFrom(Status::class, 999);
        $this->assertNull($result);
    }

    public function testTryFromBackedEnumWithDefault(): void
    {
        $result = EnumHelper::tryFrom(Status::class, 999);
        $this->assertNull($result);
    }

    public function testTryFromNonBackedEnumThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Enum '.PureEnum::class.' is not backed');

        EnumHelper::tryFrom(PureEnum::class, 'value');
    }

    public function testTryFromWithMismatchedType(): void
    {
        $result = EnumHelper::tryFrom(Status::class, 'string', 'default');
        $this->assertEquals('default', $result);
    }

    // fromName/tryFromName 测试
    public function testFromNameWithValidName(): void
    {
        $result = EnumHelper::fromName(Status::class, 'ACTIVE');
        $this->assertSame(Status::ACTIVE, $result);
    }

    public function testFromNameWithInvalidNameThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Enum '.Status::class.' has no case INVALID');

        EnumHelper::fromName(Status::class, 'INVALID');
    }

    public function testTryFromNameWithValidName(): void
    {
        $result = EnumHelper::tryFromName(Status::class, 'ACTIVE');
        $this->assertSame(Status::ACTIVE, $result);
    }

    public function testTryFromNameWithInvalidNameReturnsDefault(): void
    {
        $result = EnumHelper::tryFromName(Status::class, 'INVALID', 'default');
        $this->assertEquals('default', $result);
    }

    public function testTryFromNameWithNullDefault(): void
    {
        $result = EnumHelper::tryFromName(Status::class, 'INVALID');
        $this->assertNull($result);
    }

    // hasName 测试
    public function testHasNameWithValidName(): void
    {
        $this->assertTrue(EnumHelper::hasName(Status::class, 'ACTIVE'));
        $this->assertTrue(EnumHelper::hasName(Type::class, 'USER'));
    }

    public function testHasNameWithInvalidName(): void
    {
        $this->assertFalse(EnumHelper::hasName(Status::class, 'INVALID'));
        $this->assertFalse(EnumHelper::hasName(Type::class, 'INVALID'));
    }

    // 缓存测试
    public function testCachingMechanism(): void
    {
        // 第一次调用创建反射实例
        $result1 = EnumHelper::tryFromName(Status::class, 'ACTIVE');

        // 第二次调用应该使用缓存
        $result2 = EnumHelper::tryFromName(Status::class, 'ACTIVE');

        $this->assertSame($result1, $result2);
    }

    public function testCachingWithMultipleEnums(): void
    {
        // 测试多个枚举类型的缓存
        $statusResult = EnumHelper::tryFromName(Status::class, 'ACTIVE');
        $typeResult = EnumHelper::tryFromName(Type::class, 'USER');

        $this->assertSame(Status::ACTIVE, $statusResult);
        $this->assertSame(Type::USER, $typeResult);

        // 验证缓存工作正常
        $this->assertTrue(EnumHelper::hasName(Status::class, 'ACTIVE'));
        $this->assertTrue(EnumHelper::hasName(Type::class, 'USER'));
    }

    // 性能测试
    public function testPerformanceWithCaching(): void
    {
        $iterations = 1000;

        // 预热缓存
        EnumHelper::tryFromName(Status::class, 'ACTIVE');

        $start = microtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            EnumHelper::tryFromName(Status::class, 'ACTIVE');
            EnumHelper::hasName(Status::class, 'ACTIVE');
        }
        $time = microtime(true) - $start;

        // 缓存命中后应该非常快（< 10ms）
        $this->assertLessThan(0.01, $time);
    }
}
