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

namespace kuiper\otel\tests;

use kuiper\otel\log\ExceptionAttributeMapper;
use PHPUnit\Framework\TestCase;

/**
 * ExceptionAttributeMapper：异常 → OTel semconv exception.* 属性的映射.
 *
 * 截断策略在这里单独验证：造一条真实的超长堆栈只能靠深递归，在开启 xdebug
 * 的环境里会撞上嵌套深度限制而中断脚本，因此截断用属性值直接驱动。
 */
class ExceptionAttributeMapperTest extends TestCase
{
    public function testAttributesMapTypeMessageAndStacktrace(): void
    {
        $exception = new \RuntimeException('boom message');

        $attributes = ExceptionAttributeMapper::attributes($exception);

        $this->assertSame(\RuntimeException::class, $attributes['exception.type']);
        $this->assertSame('boom message', $attributes['exception.message']);
        $this->assertSame($exception->getTraceAsString(), $attributes['exception.stacktrace']);
    }

    /**
     * 堆栈是多行文本，整段放进单个属性值（OTel 属性值允许多行）.
     */
    public function testStacktraceKeepsMultilineText(): void
    {
        $exception = self::throwRuntimeException('boom');

        $stacktrace = ExceptionAttributeMapper::attributes($exception)['exception.stacktrace'];

        $this->assertStringContainsString("\n", $stacktrace);
        $this->assertStringContainsString('ExceptionAttributeMapperTest.php', $stacktrace);
    }

    public function testPreviousChainIsExpandedWithIndexedAttributes(): void
    {
        $root = new \RuntimeException('root cause');
        $middle = new \LogicException('middle failure', 0, $root);
        $exception = new \DomainException('top failure', 0, $middle);

        $attributes = ExceptionAttributeMapper::attributes($exception);

        $this->assertSame(\DomainException::class, $attributes['exception.type']);
        $this->assertSame(\LogicException::class, $attributes['exception.previous.0.type']);
        $this->assertSame('middle failure', $attributes['exception.previous.0.message']);
        $this->assertSame($middle->getTraceAsString(), $attributes['exception.previous.0.stacktrace']);
        $this->assertSame(\RuntimeException::class, $attributes['exception.previous.1.type']);
        $this->assertSame('root cause', $attributes['exception.previous.1.message']);
        // 链到根为止
        $this->assertArrayNotHasKey('exception.previous.2.type', $attributes);
    }

    /**
     * 链深度超过上限（5 级）时截断：只保留最内 5 级.
     */
    public function testPreviousChainBeyondDepthLimitIsDropped(): void
    {
        $exception = new \RuntimeException('level-0');
        for ($i = 1; $i <= 7; ++$i) {
            $exception = new \LogicException("level-$i", 0, $exception);
        }

        $attributes = ExceptionAttributeMapper::attributes($exception);

        // exception.type 是最外层，previous.<N> 从它的直接 cause 开始
        $this->assertSame(\LogicException::class, $attributes['exception.type']);
        $this->assertSame('level-6', $attributes['exception.previous.0.message']);
        $this->assertSame('level-2', $attributes['exception.previous.4.message']);
        $this->assertArrayNotHasKey('exception.previous.5.type', $attributes);
    }

    /**
     * 未超限的值原样返回（不追加截断标记）.
     */
    public function testShortValueIsNotTruncated(): void
    {
        $value = 'boom message';

        $this->assertSame($value, ExceptionAttributeMapper::truncate($value));
    }

    /**
     * 超长值按字节截断到上限内，并追加 ...[truncated] 标记.
     */
    public function testLongValueIsTruncatedAtByteLimit(): void
    {
        $value = str_repeat('a', ExceptionAttributeMapper::MAX_ATTRIBUTE_BYTES * 2);

        $truncated = ExceptionAttributeMapper::truncate($value);

        $this->assertLessThanOrEqual(ExceptionAttributeMapper::MAX_ATTRIBUTE_BYTES, \strlen($truncated));
        $this->assertStringEndsWith('...[truncated]', $truncated);
    }

    /**
     * 多字节字符（中文等）截断后仍必须是完整 UTF-8（mb_strcut 不切半）.
     */
    public function testTruncationKeepsUtf8Valid(): void
    {
        // 每字符 15 字节，共 30000 字节，远超上限
        $value = str_repeat('订单失败：', 2000);

        $truncated = ExceptionAttributeMapper::truncate($value);

        $this->assertLessThanOrEqual(ExceptionAttributeMapper::MAX_ATTRIBUTE_BYTES, \strlen($truncated));
        $this->assertTrue(mb_check_encoding($truncated, 'UTF-8'));
        $this->assertStringEndsWith('...[truncated]', $truncated);
    }

    /**
     * 在独立函数里抛出异常：堆栈文本才会包含抛出位置的调用帧.
     */
    private static function throwRuntimeException(string $message): \RuntimeException
    {
        try {
            throw new \RuntimeException($message);
        } catch (\RuntimeException $exception) {
            return $exception;
        }
    }
}
