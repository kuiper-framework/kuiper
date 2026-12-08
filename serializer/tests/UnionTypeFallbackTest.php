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

namespace kuiper\serializer;

use kuiper\serializer\compiler\CompiledTypeValidator;
use kuiper\serializer\compiler\TypeValidationCodeGenerator;
use kuiper\serializer\exception\TypeException;
use kuiper\serializer\fixtures\UnionTypedFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 联合类型（CompositeType）成员校验失败必须回退其余成员（TODO #46）.
 *
 * 修复前：循环按宽松 isValid 选中首个 subtype（int 成员的 isValid 对布尔值
 * 为 true）后交给严格 validator，失败即抛 TypeException 且不回退，
 * int|bool 这类 union 实际不可用。
 */
class UnionTypeFallbackTest extends TestCase
{
    /**
     * 生产装配形态（SerializerConfiguration 始终注入编译验证器）.
     */
    private static function strictSerializer(): Serializer
    {
        return new Serializer(null, [], new CompiledTypeValidator(new TypeValidationCodeGenerator()));
    }

    /**
     * 裸路径：new Serializer()，没有编译验证器，成员校验回退宽松 isValid.
     */
    private static function bareSerializer(): Serializer
    {
        return new Serializer();
    }

    /**
     * @return iterable<string, array{0: string, 1: mixed, 2: mixed}>
     */
    public static function unionFallbackProvider(): iterable
    {
        // bool 成员排在后面：int 成员宽松匹配但严格校验失败，必须回退到 bool
        yield 'int|bool accepts true' => ['int|bool', true, true];
        yield 'int|bool accepts false' => ['int|bool', false, false];
        // bool 成员排在前面：声明顺序不影响结果
        yield 'bool|int accepts true' => ['bool|int', true, true];
        yield 'bool|int accepts false' => ['bool|int', false, false];
        // int 成员严格校验通过时不回退
        yield 'int|bool keeps int' => ['int|bool', 1, 1];
        yield 'int|bool keeps zero' => ['int|bool', 0, 0];
        // 数组成员的回退：元素逐个严格校验，int[] 失败后回退 bool[]
        yield 'int[]|bool[] accepts bools' => ['int[]|bool[]', [true, false], [true, false]];
        yield 'bool[]|int[] accepts bools' => ['bool[]|int[]', [true, false], [true, false]];
        yield 'int[]|bool[] keeps ints' => ['int[]|bool[]', [1, 2], [1, 2]];
        // 空数组：两个成员都能通过，按声明顺序取首个
        yield 'int[]|bool[] accepts empty' => ['int[]|bool[]', [], []];
        // 非 int/bool 的联合类型：string 成员严格校验失败后回退 int
        yield 'string|int accepts int' => ['string|int', 123, 123];
        yield 'int|string accepts non numeric string' => ['int|string', 'hello', 'hello'];
        // int 成员的严格 validator 本就接受数字字符串（既有语义），无需回退
        yield 'int|bool accepts numeric string as int' => ['int|bool', '1', 1];
        // bool[] 成员整体通过（bool validator 接受 1/0/'1'/'0'），int[] 成员
        // 逐元素失败后回退到 bool[]，元素按 bool 成员转换
        yield 'int[]|bool[] falls back to bool[] for mixed elements' => ['int[]|bool[]', [1, true], [true, true]];
        // 三成员：前两个成员失败后回退到第三个
        yield 'int|bool|string accepts string' => ['int|bool|string', 'abc', 'abc'];
        yield 'int|bool|string accepts true' => ['int|bool|string', true, true];
    }

    #[DataProvider('unionFallbackProvider')]
    public function testUnionFallsBackToNextMember(string $type, mixed $value, mixed $expected): void
    {
        $this->assertSame($expected, self::strictSerializer()->denormalize($value, $type));
    }

    /**
     * @return iterable<string, array{0: string, 1: mixed}>
     */
    public static function unionMismatchProvider(): iterable
    {
        yield 'int|bool rejects string' => ['int|bool', 'abc'];
        yield 'int|bool rejects float' => ['int|bool', 1.5];
        yield 'int|bool rejects array' => ['int|bool', []];
        yield 'int|bool rejects object' => ['int|bool', new \stdClass()];
        yield 'int[]|bool[] rejects strings' => ['int[]|bool[]', ['x']];
        yield 'int[]|bool[] rejects scalar' => ['int[]|bool[]', 1];
        yield 'int|bool|string rejects float' => ['int|bool|string', 1.5];
    }

    /**
     * 回退不得降低严格性：所有成员都不匹配时仍抛类型错误.
     *
     */
    #[DataProvider('unionMismatchProvider')]
    public function testUnionStillRejectsValuesNoMemberAccepts(string $type, mixed $value): void
    {
        foreach ([self::strictSerializer(), self::bareSerializer()] as $serializer) {
            try {
                $serializer->denormalize($value, $type);
                $this->fail(sprintf('Expected TypeException for %s given %s', $type, get_debug_type($value)));
            } catch (TypeException $e) {
                $this->assertStringContainsString('Value does not match type '.$type, $e->getMessage());
            }
        }
    }

    public function testUnionNullabilityIsUnchanged(): void
    {
        $this->assertNull(self::strictSerializer()->denormalize(null, 'int|bool|null'));

        $this->expectException(TypeException::class);
        $this->expectExceptionMessage('does not allow null value');
        self::strictSerializer()->denormalize(null, 'int|bool');
    }

    public function testFromJsonUnion(): void
    {
        $this->assertTrue(self::strictSerializer()->fromJson('true', 'int|bool'));
        $this->assertFalse(self::strictSerializer()->fromJson('false', 'int|bool'));
        $this->assertSame(1, self::strictSerializer()->fromJson('1', 'int|bool'));
        $this->assertSame([true, false], self::strictSerializer()->fromJson('[true, false]', 'int[]|bool[]'));
    }

    /**
     * 下游迁移实测形态：setter 签名 int|bool，DB 存量布尔值.
     */
    public function testSetterTypedIntBoolAcceptsBoolean(): void
    {
        $object = self::strictSerializer()->fromJson('{"flag": true, "nullable": false}', UnionTypedFixture::class);

        $this->assertInstanceOf(UnionTypedFixture::class, $object);
        $this->assertTrue($object->flag);
        $this->assertFalse($object->nullable);
    }

    public function testSetterTypedIntBoolKeepsInt(): void
    {
        $object = self::strictSerializer()->fromJson('{"flag": 1}', UnionTypedFixture::class);

        $this->assertInstanceOf(UnionTypedFixture::class, $object);
        $this->assertSame(1, $object->flag);
    }

    public function testSetterTypedIntBoolStillRejectsMismatch(): void
    {
        $this->expectException(TypeException::class);
        self::strictSerializer()->fromJson('{"flag": "abc"}', UnionTypedFixture::class);
    }

    // ========== 裸路径（validator 缺席）==========

    public function testBarePathFallsBackWhenMemberValidationFails(): void
    {
        // int[] 成员在裸路径同样校验失败（元素 false 不通过 int filter），回退 bool[]
        $this->assertSame([true, false], self::bareSerializer()->denormalize([true, false], 'int[]|bool[]'));
        $this->assertSame([true, false], self::bareSerializer()->denormalize([true, false], 'bool[]|int[]'));
    }

    /**
     * 裸路径的成员校验本身就是宽松 isValid（validator 缺席时的既有语义），
     * int 成员对布尔值「宽松匹配」且不失败，因此没有回退可言：按声明顺序
     * 取首个宽松匹配的成员。修复不改变这一语义，只在成员校验失败时回退.
     */
    public function testBarePathKeepsLooseMemberMatching(): void
    {
        $this->assertSame(1, self::bareSerializer()->denormalize(true, 'int|bool'));
        $this->assertTrue(self::bareSerializer()->denormalize(true, 'bool|int'));
    }
}
