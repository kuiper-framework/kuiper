<?php

declare(strict_types=1);

namespace kuiper\web\logging;

use PHPUnit\Framework\TestCase;

class FixedDateFormatter implements DateFormatterInterface
{
    public function format(float $time): string
    {
        return 'fixed-date';
    }
}

/**
 * 自定义 DateFormatterInterface 实例（可调用对象）不能被替换成默认格式。
 */
class FormatterDateFormatTest extends TestCase
{
    public function testJsonFormatterKeepsCustomDateFormatter(): void
    {
        $formatter = new FixedDateFormatter();

        $this->assertSame($formatter, $this->dateFormatterOf(new JsonFormatter(dateFormat: $formatter)));
        $this->assertSame($formatter, $this->dateFormatterOf(new TextFormatter(dateFormat: $formatter)));
    }

    public function testFormatStringIsStillAccepted(): void
    {
        $this->assertInstanceOf(DateFormatter::class, $this->dateFormatterOf(new JsonFormatter(dateFormat: 'Y-m-d')));
    }

    private function dateFormatterOf(JsonFormatter|TextFormatter $formatter): DateFormatterInterface
    {
        $property = new \ReflectionProperty($formatter::class, 'dateFormatter');

        return $property->getValue($formatter);
    }
}
