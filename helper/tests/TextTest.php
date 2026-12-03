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

class TextTest extends TestCase
{
    // camelCase 测试
    public function testCamelCaseWithUnderscore(): void
    {
        $this->assertEquals('CocoBongo', Text::camelCase('coco_bongo'));
        $this->assertEquals('FooBar', Text::camelCase('foo_bar'));
    }

    public function testCamelCaseWithCustomDelimiter(): void
    {
        $this->assertEquals('CocoBongo', Text::camelCase('coco-bongo', '-'));
        $this->assertEquals('FooBar', Text::camelCase('foo.bar', '.'));
    }

    public function testCamelCaseWithMultipleDelimiters(): void
    {
        $this->assertEquals('FooBarBaz', Text::camelCase('foo_bar-baz', '_-'));
    }

    public function testCamelCaseWithEmptyString(): void
    {
        $this->assertEquals('', Text::camelCase(''));
    }

    // snakeCase 测试
    public function testSnakeCaseWithCamel(): void
    {
        $this->assertEquals('coco_bongo', Text::snakeCase('CocoBongo'));
        $this->assertEquals('foo_bar', Text::snakeCase('FooBar'));
    }

    public function testSnakeCaseWithCustomDelimiter(): void
    {
        $this->assertEquals('coco-bongo', Text::snakeCase('CocoBongo', '-'));
    }

    public function testSnakeCaseWithAlreadySnakeCase(): void
    {
        $this->assertEquals('foo_bar', Text::snakeCase('foo_bar'));
    }

    // truncate 测试（重点：多字节字符）
    public function testTruncateShortText(): void
    {
        $this->assertEquals('Hello', Text::truncate('Hello', 10));
        $this->assertEquals('Hello World', Text::truncate('Hello World', 11));
    }

    public function testTruncateLongEnglishText(): void
    {
        // 'Hello World' 长度为 11, maxLength 8 应该截断
        $this->assertEquals('Hello...', Text::truncate('Hello World', 8));
        // maxLength 11 等于文本长度,不应该截断
        $this->assertEquals('Hello World', Text::truncate('Hello World', 11));
    }

    public function testTruncateChineseText(): void
    {
        // 多字节字符测试
        $text = '测试文本测试文本';
        $result = Text::truncate($text, 5);
        $this->assertEquals('测试...', $result);

        // 验证不会截断多字节字符
        $this->assertEquals(5, mb_strlen($result, 'UTF-8'));
    }

    public function testTruncateWithShortMaxLength(): void
    {
        // maxLength < suffix length
        $this->assertEquals('...', Text::truncate('Long text', 2));
        $this->assertEquals('...', Text::truncate('测试文本', 2));
    }

    public function testTruncatePreservesEncoding(): void
    {
        // 确保不会产生乱码
        $chinese = '这是一段很长的中文文本需要被截断';
        $result = Text::truncate($chinese, 10);
        $this->assertEquals('这是一段很长的...', $result);

        // 验证 UTF-8 编码正确
        $this->assertEquals(mb_strlen($result, 'UTF-8'), 10);
    }

    public function testTruncateWithCustomSuffix(): void
   {
        $this->assertEquals('Hello>>>', Text::truncate('Hello World', 8, '>>>'));
    }

    // isEmpty/isNotEmpty 测试
    public function testIsEmptyWithNull(): void
    {
        $this->assertTrue(Text::isEmpty(null));
    }

    public function testIsEmptyWithEmptyString(): void
    {
        $this->assertTrue(Text::isEmpty(''));
    }

    public function testIsNotEmptyWithText(): void
    {
        $this->assertTrue(Text::isNotEmpty('hello'));
    }

    public function testIsNotEmptyWithNull(): void
    {
        $this->assertFalse(Text::isNotEmpty(null));
    }

    // isInteger 测试
    public function testIsIntegerWithValidString(): void
    {
        $this->assertTrue(Text::isInteger('123'));
        $this->assertTrue(Text::isInteger('0'));
    }

    public function testIsIntegerWithInvalidString(): void
    {
        $this->assertFalse(Text::isInteger('12.3'));
        $this->assertFalse(Text::isInteger('abc'));
        $this->assertFalse(Text::isInteger('12a'));
    }

    // upper/lower 测试
    public function testLowerWithUTF8(): void
    {
        $this->assertEquals('hello', Text::lower('HELLO'));
        $this->assertEquals('café', Text::lower('CAFÉ'));
    }

    public function testUpperWithUTF8(): void
    {
        $this->assertEquals('HELLO', Text::upper('hello'));
        $this->assertEquals('CAFÉ', Text::upper('café'));
    }

    // underscore/humanize 测试
    public function testUnderscore(): void
    {
        $this->assertEquals('look_behind', Text::underscore('look behind'));
        $this->assertEquals('Awesome_Phalcon', Text::underscore('Awesome Phalcon'));
    }

    public function testHumanize(): void
    {
        $this->assertEquals('start a horse', Text::humanize('start-a-horse'));
        $this->assertEquals('five cats', Text::humanize('five_cats'));
    }

    // 性能测试
    public function testCamelCasePerformance(): void
    {
        $iterations = 1000;
        $start = microtime(true);

        for ($i = 0; $i < $iterations; ++$i) {
            Text::camelCase('user_profile_name');
        }

        $time = microtime(true) - $start;
        // 性能应该小于 10ms
        $this->assertLessThan(0.01, $time);
    }

    public function testTruncatePerformance(): void
    {
        $longText = str_repeat('测试文本', 1000);
        $iterations = 1000;
        $start = microtime(true);

        for ($i = 0; $i < $iterations; ++$i) {
            Text::truncate($longText, 100);
        }

        $time = microtime(true) - $start;
        // 性能应该小于 100ms
        $this->assertLessThan(0.1, $time);
    }

    // startsWith 测试 (deprecated 方法仍需测试)
    public function testStartsWith(): void
    {
        $this->assertTrue(Text::startsWith('Hello', 'He'));
        $this->assertTrue(Text::startsWith('Hello', 'he'));
        $this->assertFalse(Text::startsWith('Hello', 'he', false));
    }

    public function testStartsWithEmptyNeedle(): void
    {
        // 空的 needle 应该返回 true
        $this->assertTrue(Text::startsWith('Hello', ''));
        $this->assertTrue(Text::startsWith('', ''));
    }

    public function testStartsWithCaseSensitive(): void
    {
        $this->assertTrue(Text::startsWith('Hello', 'He', false));
        $this->assertFalse(Text::startsWith('Hello', 'he', false));
        $this->assertFalse(Text::startsWith('Hello', 'HE', false));
    }

    public function testStartsWithLongerNeedle(): void
    {
        $this->assertFalse(Text::startsWith('Hi', 'Hello'));
        $this->assertFalse(Text::startsWith('', 'test'));
    }

    // endsWith 测试 (deprecated 方法仍需测试)
    public function testEndsWith(): void
    {
        $this->assertTrue(Text::endsWith('Hello', 'llo'));
        $this->assertTrue(Text::endsWith('Hello', 'LLO'));
        $this->assertFalse(Text::endsWith('Hello', 'LLO', false));
    }

    public function testEndsWithEmptyNeedle(): void
    {
        // 空的 needle 应该返回 true
        $this->assertTrue(Text::endsWith('Hello', ''));
        $this->assertTrue(Text::endsWith('', ''));
    }

    public function testEndsWithCaseSensitive(): void
    {
        $this->assertTrue(Text::endsWith('Hello', 'llo', false));
        $this->assertFalse(Text::endsWith('Hello', 'LLO', false));
        $this->assertTrue(Text::endsWith('Hello', 'llo', false));
    }

    public function testEndsWithLongerNeedle(): void
    {
        $this->assertFalse(Text::endsWith('Hi', 'Hello'));
        $this->assertFalse(Text::endsWith('', 'test'));
    }

    // snakeCase 边界测试
    public function testSnakeCaseWithMultipleWords(): void
    {
        $this->assertEquals('foo_bar_baz', Text::snakeCase('FooBarBaz'));
        $this->assertEquals('my_class_name', Text::snakeCase('MyClassName'));
    }

    public function testSnakeCaseWithSpaces(): void
    {
        $this->assertEquals('foo_bar', Text::snakeCase('Foo Bar'));
        $this->assertEquals('hello_world_test', Text::snakeCase('Hello World Test'));
    }

    public function testSnakeCaseWithNumbers(): void
    {
        $this->assertEquals('test1_value', Text::snakeCase('Test1Value'));
    }

    // camelCase 边界测试
    public function testCamelCaseWithSingleWord(): void
    {
        $this->assertEquals('Foo', Text::camelCase('foo'));
        $this->assertEquals('Bar', Text::camelCase('bar'));
    }

    public function testCamelCasePreservesCase(): void
    {
        $this->assertEquals('FooBar', Text::camelCase('foo_bar'));
    }

    // upper/lower encoding 测试
    public function testLowerWithDifferentEncoding(): void
    {
        $this->assertEquals('café', Text::lower('CAFÉ', 'UTF-8'));
        // 'SS'.lower() 在德语中是 'ss',不是 'ß'
        $this->assertEquals('ss', Text::lower('SS', 'UTF-8'));
    }

    public function testUpperWithDifferentEncoding(): void
    {
        $this->assertEquals('CAFÉ', Text::upper('café', 'UTF-8'));
    }

    // isEmpty/isNotEmpty 边界测试
    public function testIsEmptyWithWhitespace(): void
    {
        // 空白字符不是空字符串
        $this->assertFalse(Text::isEmpty('   '));
        $this->assertFalse(Text::isEmpty("\t"));
        $this->assertFalse(Text::isEmpty("\n"));
    }

    public function testIsNotEmptyWithWhitespace(): void
    {
        $this->assertTrue(Text::isNotEmpty('   '));
        $this->assertTrue(Text::isNotEmpty("\t"));
        $this->assertTrue(Text::isNotEmpty("\n"));
    }

    // truncate 边界测试
    public function testTruncateWithExactLength(): void
    {
        $text = 'Hello';
        // maxLength 正好等于文本长度,不应该截断
        $this->assertEquals('Hello', Text::truncate($text, 5));
        // maxLength 大于文本长度,不应该截断
        $this->assertEquals('Hello', Text::truncate($text, 8));
    }

    public function testTruncateWithZeroMaxLength(): void
    {
        $this->assertEquals('...', Text::truncate('Hello', 0));
    }

    public function testTruncateWithEmptyString(): void
    {
        $this->assertEquals('', Text::truncate('', 10));
    }

    // underscore/humanize 边界测试
    public function testUnderscoreWithMultipleSpaces(): void
    {
        $this->assertEquals('look_behind', Text::underscore('look   behind'));
        $this->assertEquals('test_case', Text::underscore('  test  case  '));
    }

    public function testHumanizeWithMultipleSeparators(): void
    {
        $this->assertEquals('start a horse', Text::humanize('start---a---horse'));
        $this->assertEquals('five cats', Text::humanize('five___cats'));
    }

    public function testHumanizeWithMixedSeparators(): void
    {
        $this->assertEquals('start a horse', Text::humanize('start-_-a-_-horse'));
    }
}
