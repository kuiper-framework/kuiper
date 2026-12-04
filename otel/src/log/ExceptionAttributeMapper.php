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

namespace kuiper\otel\log;

use OpenTelemetry\SemConv\Attributes\ExceptionAttributes;

/**
 * 异常 → OTel 稳定语义约定（semconv）的 exception.* 属性映射.
 *
 * 独立成类而不是塞在 `OtelLogHandler` 里：截断策略需要能脱离「构造一条真实
 * 超长堆栈」单独验证——真实超长堆栈只能靠深递归造出来，在开启 xdebug 的
 * 环境里会撞上嵌套深度限制而中断脚本。
 */
final class ExceptionAttributeMapper
{
    /**
     * 单个属性值的字节上限（8KB）.
     *
     * OTel SDK 默认不限制属性值长度（attributeValueLengthLimit = PHP_INT_MAX），
     * 但一条超长堆栈会把 OTLP 报文撑大到后端缓冲上限（Collector / Loki 等的
     * 常见单条上限在 8KB~64KB），因此在导出前先行截断，保证单条记录大小可控。
     * 截断按字节计，`mb_strcut()` 保证 UTF-8 多字节字符不会被切半，并追加
     * `...[truncated]` 标记让分析方能识别非完整堆栈。
     */
    public const MAX_ATTRIBUTE_BYTES = 8192;

    /**
     * exception.previous.* 异常链的最大展开深度.
     *
     * previous 链超长通常是代码缺陷（异常包装循环），5 级已足够定位根因；
     * 超出部分直接丢弃，避免属性数量随链深无限增长（SDK 默认单记录属性数
     * 上限 128，属性过多会被 SDK 丢弃整条记录）。
     */
    public const MAX_PREVIOUS_DEPTH = 5;

    /** 截断后追加的标记（分析方据此判断堆栈是否完整） */
    private const TRUNCATION_SUFFIX = '...[truncated]';

    /**
     * 异常 → exception.* 属性.
     *
     * - exception.type：动态类型（完全限定类名，semconv 要求优先取动态类型）；
     * - exception.message：getMessage()（semconv 提示该属性可能含敏感信息，
     *   脱敏应由采集侧策略处理）；
     * - exception.stacktrace：getTraceAsString()，完整多行字符串（单属性值
     *   允许多行）。
     *
     * previous 异常链展开为序号属性 exception.previous.<N>.{type,message,stacktrace}。
     * 取舍：semconv 没有为异常链定义标准键，另一个选择是把链并入
     * exception.stacktrace 文本（"Caused by" 风格）——那会丢掉链上异常的结构化
     * 检索能力，而按异常类名/消息检索正是本改造的目标，因此选择序号属性；
     * 代价是属性数量随链深增长，用 MAX_PREVIOUS_DEPTH 封顶。
     *
     * @return array<string, string>
     */
    public static function attributes(\Throwable $exception): array
    {
        $attributes = [
            ExceptionAttributes::EXCEPTION_TYPE => get_class($exception),
            ExceptionAttributes::EXCEPTION_MESSAGE => self::truncate($exception->getMessage()),
            ExceptionAttributes::EXCEPTION_STACKTRACE => self::truncate($exception->getTraceAsString()),
        ];

        $previous = $exception->getPrevious();
        for ($depth = 0; $previous instanceof \Throwable && $depth < self::MAX_PREVIOUS_DEPTH; ++$depth) {
            $prefix = sprintf('exception.previous.%d.', $depth);
            $attributes[$prefix.'type'] = get_class($previous);
            $attributes[$prefix.'message'] = self::truncate($previous->getMessage());
            $attributes[$prefix.'stacktrace'] = self::truncate($previous->getTraceAsString());
            $previous = $previous->getPrevious();
        }

        return $attributes;
    }

    /**
     * 属性值截断：超过 MAX_ATTRIBUTE_BYTES 时按字节截断（mb_strcut 不切坏
     * UTF-8 多字节字符），追加 TRUNCATION_SUFFIX 标记.
     */
    public static function truncate(string $value): string
    {
        $limit = self::MAX_ATTRIBUTE_BYTES - \strlen(self::TRUNCATION_SUFFIX);
        if (\strlen($value) <= $limit) {
            return $value;
        }

        return mb_strcut($value, 0, $limit, 'UTF-8').self::TRUNCATION_SUFFIX;
    }
}
