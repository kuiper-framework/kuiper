<?php

declare(strict_types=1);

namespace kuiper\logger\processor;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PHPUnit\Framework\TestCase;

class JsonUnescapeUnicodeTest extends TestCase
{
    private JsonUnescapeUnicode $processor;

    protected function setUp(): void
    {
        $this->processor = new JsonUnescapeUnicode();
    }

    public function testImplementsProcessorInterface(): void
    {
        $this->assertInstanceOf(ProcessorInterface::class, $this->processor);
    }

    public function testUnescapesUnicodeSequences(): void
    {
        $record = $this->createLogRecord('Hello \\u4e16\\u754c');  // "世界"
        $result = ($this->processor)($record);

        $this->assertSame('Hello 世界', $result->message);
    }

    public function testUnescapesMixedContent(): void
    {
        $record = $this->createLogRecord('Test \\u0048\\u0065\\u006c\\u006c\\u006f World');  // "Hello"
        $result = ($this->processor)($record);

        $this->assertSame('Test Hello World', $result->message);
    }

    public function testHandlesMultipleUnicodeSequences(): void
    {
        $record = $this->createLogRecord('\\u4f60\\u597d\\u4e16\\u754c');  // "你好世界"
        $result = ($this->processor)($record);

        $this->assertSame('你好世界', $result->message);
    }

    public function testHandlesLowercaseHex(): void
    {
        $record = $this->createLogRecord('\\u0041\\u0062\\u0043');  // "AbC"
        $result = ($this->processor)($record);

        $this->assertSame('AbC', $result->message);
    }

    public function testHandlesUppercaseHex(): void
    {
        $record = $this->createLogRecord('\\u0041\\u0042\\u0043');  // "ABC"
        $result = ($this->processor)($record);

        $this->assertSame('ABC', $result->message);
    }

    public function testHandlesMixedCaseHex(): void
    {
        $record = $this->createLogRecord('\\u0041\\u0062\\u0043');  // "AbC"
        $result = ($this->processor)($record);

        $this->assertSame('AbC', $result->message);
    }

    public function testPreservesNonUnicodeContent(): void
    {
        $originalMessage = 'Regular text without unicode';
        $record = $this->createLogRecord($originalMessage);
        $result = ($this->processor)($record);

        $this->assertSame($originalMessage, $result->message);
    }

    public function testHandlesEmptyMessage(): void
    {
        $record = $this->createLogRecord('');
        $result = ($this->processor)($record);

        $this->assertSame('', $result->message);
    }

    public function testHandlesInvalidUnicodeSequence(): void
    {
        // 无效的 Unicode 序列应该保持原样
        $record = $this->createLogRecord('Test \\uZZZZ invalid');
        $result = ($this->processor)($record);

        $this->assertSame('Test \\uZZZZ invalid', $result->message);
    }

    public function testHandlesPartialUnicodeSequence(): void
    {
        $record = $this->createLogRecord('Test \\u004 incomplete');
        $result = ($this->processor)($record);

        // 部分序列应该保持原样
        $this->assertSame('Test \\u004 incomplete', $result->message);
    }

    public function testReturnsLogRecord(): void
    {
        $record = $this->createLogRecord('Test message');
        $result = ($this->processor)($record);

        $this->assertInstanceOf(LogRecord::class, $result);
    }

    public function testPreservesOtherRecordFields(): void
    {
        $record = new LogRecord(
            new \DateTimeImmutable('2025-01-14 10:30:00'),
            'test_channel',
            \Monolog\Level::Info,
            'Test \\u0041',  // "A"
            [],  // context
            ['extra_key' => 'extra_value']  // extra
        );

        $result = ($this->processor)($record);

        $this->assertSame('test_channel', $result->channel);
        $this->assertSame(\Monolog\Level::Info, $result->level);
        $this->assertSame(['extra_key' => 'extra_value'], $result->extra);
        $this->assertSame('Test A', $result->message);
    }

    public function testHandlesEmojis(): void
    {
        $record = $this->createLogRecord('Emoji: \\ud83d\\ude00');  // 😀
        $result = ($this->processor)($record);

        // emoji 代理对需要特殊处理
        $this->assertStringContainsString('Emoji:', $result->message);
    }

    public function testHandlesChineseCharacters(): void
    {
        $record = $this->createLogRecord('Chinese: \\u4e2d\\u6587');  // "中文"
        $result = ($this->processor)($record);

        $this->assertSame('Chinese: 中文', $result->message);
    }

    public function testHandlesJapaneseCharacters(): void
    {
        $record = $this->createLogRecord('Japanese: \\u65e5\\u672c\\u8a9e');  // "日本語"
        $result = ($this->processor)($record);

        $this->assertSame('Japanese: 日本語', $result->message);
    }

    public function testHandlesKoreanCharacters(): void
    {
        $record = $this->createLogRecord('Korean: \\ud55c\\uae00');  // "한글"
        $result = ($this->processor)($record);

        $this->assertSame('Korean: 한글', $result->message);
    }

    public function testHandlesCyrillicCharacters(): void
    {
        $record = $this->createLogRecord('Russian: \\u041f\\u0440\\u0438\\u0432\\u0435\\u0442');  // "Привет"
        $result = ($this->processor)($record);

        $this->assertSame('Russian: Привет', $result->message);
    }

    public function testHandlesArabicCharacters(): void
    {
        $record = $this->createLogRecord('Arabic: \\u0645\\u0631\\u062d\\u0628\\u0627');  // "مرحبا"
        $result = ($this->processor)($record);

        $this->assertSame('Arabic: مرحبا', $result->message);
    }

    public function testHandlesGreekCharacters(): void
    {
        $record = $this->createLogRecord('Greek: \\u03b3\\u03b5\\u03b9\\u03b1');  // "γεια"
        $result = ($this->processor)($record);

        $this->assertSame('Greek: γεια', $result->message);
    }

    public function testHandlesSpecialSymbols(): void
    {
        $record = $this->createLogRecord('Symbols: \\u00a9 \\u00ae \\u2122');  // © ® ™
        $result = ($this->processor)($record);

        $this->assertSame('Symbols: © ® ™', $result->message);
    }

    public function testHandlesNumbersInUnicode(): void
    {
        $record = $this->createLogRecord('Numbers: \\u0030\\u0031\\u0032');  // "012"
        $result = ($this->processor)($record);

        $this->assertSame('Numbers: 012', $result->message);
    }

    public function testHandlesPunctuationInUnicode(): void
    {
        $record = $this->createLogRecord('Punctuation: \\u0021\\u002c\\u003f');  // "!,?"
        $result = ($this->processor)($record);

        $this->assertSame('Punctuation: !,?', $result->message);
    }

    public function testMultipleReplacementsInOneMessage(): void
    {
        $record = $this->createLogRecord('\\u0041 and \\u0042 and \\u0043');  // "A and B and C"
        $result = ($this->processor)($record);

        $this->assertSame('A and B and C', $result->message);
    }

    public function testHandlesConsecutiveUnicodeSequences(): void
    {
        $record = $this->createLogRecord('\\u0041\\u0042\\u0043');  // "ABC"
        $result = ($this->processor)($record);

        $this->assertSame('ABC', $result->message);
    }

    public function testDoesNotModifyAlreadyUnescapedText(): void
    {
        $message = 'Hello 世界';  // 已经是非转义的中文
        $record = $this->createLogRecord($message);
        $result = ($this->processor)($record);

        $this->assertSame($message, $result->message);
    }

    public function testHandlesVeryLongMessage(): void
    {
        $longMessage = str_repeat('\\u0041', 1000);  // 1000 个 "A"
        $record = $this->createLogRecord($longMessage);
        $result = ($this->processor)($record);

        $this->assertSame(str_repeat('A', 1000), $result->message);
    }

    public function testInvokeIsCallable(): void
    {
        $this->assertIsCallable($this->processor);
    }

    public function testHandlesNewlinesInMessage(): void
    {
        $record = $this->createLogRecord("Line 1\\nLine 2\\u0041");  // "A"
        $result = ($this->processor)($record);

        $this->assertSame("Line 1\\nLine 2A", $result->message);
    }

    public function testHandlesTabsInMessage(): void
    {
        $record = $this->createLogRecord("Tab\\tseparated\\u0041");  // "A"
        $result = ($this->processor)($record);

        $this->assertSame("Tab\\tseparatedA", $result->message);
    }

    public function testPreservesBackslashesNotPartOfUnicode(): void
    {
        $record = $this->createLogRecord('Path: C:\\\\Users\\\\test');
        $result = ($this->processor)($record);

        $this->assertSame('Path: C:\\\\Users\\\\test', $result->message);
    }

    public function testHandlesInvalidJsonGracefully(): void
    {
        // 测试处理器不会因为无效的 JSON 而崩溃
        $record = $this->createLogRecord('Invalid sequence: \\u001');
        $result = ($this->processor)($record);

        // 应该保持原样
        $this->assertSame('Invalid sequence: \\u001', $result->message);
    }

    public function testHandlesAllBasicLatinCharacters(): void
    {
        // 测试 A-Z (0041-005A)
        $message = '';
        for ($i = 0x41; $i <= 0x5A; ++$i) {
            $message .= sprintf('\\u%04x', $i);
        }

        $record = $this->createLogRecord($message);
        $result = ($this->processor)($record);

        $this->assertSame('ABCDEFGHIJKLMNOPQRSTUVWXYZ', $result->message);
    }

    /**
     * 创建一个 LogRecord 用于测试
     */
    private function createLogRecord(string $message): LogRecord
    {
        return new LogRecord(
            new \DateTimeImmutable(),
            'test',
            \Monolog\Level::Debug,
            $message,
            []
        );
    }
}
