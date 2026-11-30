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

use kuiper\db\converter\JoinerConverter;
use kuiper\db\metadata\ColumnInterface;
use PHPUnit\Framework\TestCase;

/**
 * 以分隔符拼接的数组列.
 */
class JoinerConverterTest extends TestCase
{
    public function testArrayIsJoinedByDefaultDelimiter(): void
    {
        $converter = new JoinerConverter();

        $this->assertSame('a|b', $converter->convertToDatabaseColumn(['a', 'b'], $this->createColumn()));
    }

    public function testCustomDelimiterIsUsed(): void
    {
        $converter = new JoinerConverter(',');

        $this->assertSame('1,2,3', $converter->convertToDatabaseColumn([1, 2, 3], $this->createColumn()));
    }

    public function testNonArrayAttributeIsRejected(): void
    {
        $converter = new JoinerConverter();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('attribute should be array');

        $converter->convertToDatabaseColumn('a', $this->createColumn());
    }

    public function testNullElementBecomesEmptyString(): void
    {
        $converter = new JoinerConverter();

        $this->assertSame('a|', $converter->convertToDatabaseColumn(['a', null], $this->createColumn()));
    }

    public function testStringableElementIsConvertedToString(): void
    {
        $converter = new JoinerConverter();

        $this->assertSame('a|b', $converter->convertToDatabaseColumn(['a', new JoinerConverterStringable('b')], $this->createColumn()));
    }

    public function testStringIsSplitBackToArray(): void
    {
        $converter = new JoinerConverter();

        $this->assertSame(['a', 'b'], $converter->convertToEntityAttribute('a|b', $this->createColumn()));
    }

    public function testEmptyStringBecomesEmptyArray(): void
    {
        $converter = new JoinerConverter();

        $this->assertSame([], $converter->convertToEntityAttribute('', $this->createColumn()));
    }

    public function testNonStringDatabaseValueBecomesEmptyArray(): void
    {
        $converter = new JoinerConverter();

        $this->assertSame([], $converter->convertToEntityAttribute(null, $this->createColumn()));
    }

    public function testAroundModeWrapsValueWithDelimiter(): void
    {
        $converter = new JoinerConverter('|', true);

        $this->assertSame('|a|b|', $converter->convertToDatabaseColumn(['a', 'b'], $this->createColumn()));
    }

    public function testAroundModeTrimsDelimiterOnRead(): void
    {
        $converter = new JoinerConverter('|', true);

        $this->assertSame(['a', 'b'], $converter->convertToEntityAttribute('|a|b|', $this->createColumn()));
        $this->assertSame(['a', 'b'], $converter->convertToEntityAttribute('a|b', $this->createColumn()));
    }

    public function testCustomDelimiterIsUsedOnRead(): void
    {
        $converter = new JoinerConverter(',');

        $this->assertSame(['1', '2', '3'], $converter->convertToEntityAttribute('1,2,3', $this->createColumn()));
    }

    public function testMultiCharacterDelimiterIsNotTrimmedCharacterWise(): void
    {
        // trim() 的第二参是字符集，多字符分隔符会被逐字符裁剪
        $converter = new JoinerConverter('::');

        $this->assertSame([':a'], $converter->convertToEntityAttribute(':a', $this->createColumn()));
        $this->assertSame(['a:'], $converter->convertToEntityAttribute('a:', $this->createColumn()));
        $this->assertSame(['a', 'b'], $converter->convertToEntityAttribute('a::b', $this->createColumn()));
    }

    public function testMultiCharacterAroundModeStripsWholeDelimiter(): void
    {
        $converter = new JoinerConverter('::', true);

        $this->assertSame(['a', 'b'], $converter->convertToEntityAttribute('::a::b::', $this->createColumn()));
        $this->assertSame([], $converter->convertToEntityAttribute('::::', $this->createColumn()));
    }

    public function testEmptyElementsAreKeptOnRead(): void
    {
        $converter = new JoinerConverter();

        $this->assertSame(['', 'a'], $converter->convertToEntityAttribute('|a', $this->createColumn()));
        $this->assertSame(['a', ''], $converter->convertToEntityAttribute('a|', $this->createColumn()));
    }

    public function testAroundModeRoundTripsEmptyElements(): void
    {
        $converter = new JoinerConverter('|', true);

        $this->assertSame(['', 'a'], $converter->convertToEntityAttribute(
            $converter->convertToDatabaseColumn(['', 'a'], $this->createColumn()),
            $this->createColumn()
        ));
        $this->assertSame(['a', ''], $converter->convertToEntityAttribute(
            $converter->convertToDatabaseColumn(['a', ''], $this->createColumn()),
            $this->createColumn()
        ));
    }

    private function createColumn(): ColumnInterface
    {
        return $this->createStub(ColumnInterface::class);
    }
}

class JoinerConverterStringable implements \Stringable
{
    public function __construct(private readonly string $value)
    {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
