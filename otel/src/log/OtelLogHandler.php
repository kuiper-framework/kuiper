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

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use OpenTelemetry\API\Logs\Severity;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Logs\LoggerProviderInterface;
use OpenTelemetry\SDK\Logs\PsrSeverityMapperInterface;

/**
 * 把 Monolog 日志转发到 OpenTelemetry Logs 信号的 handler.
 *
 * 挂在 Monolog logger 上，业务照旧写 `$logger->info(...)`，本 handler 负责把
 * 日志转成 OTel LogRecord 并交给 LoggerProvider（批量导出到 OTLP Collector）。
 *
 * 设计要点：
 * - 级别映射复用 SDK 的 `PsrSeverityMapperInterface::SEVERITY_NUMBER`
 *   （monolog Level → PSR-3 级别名 → OTel SeverityNumber）；
 * - trace 关联不写成普通 attribute，而是把当前 OTel Context 挂到 LogRecord 上，
 *   SDK 在导出时据此填充日志的一级字段 trace_id / span_id / trace_flags
 *   （logs data model 的约定，见 LogsConverter）；
 * - 异常（monolog 约定放在 context['exception']）经 ExceptionAttributeMapper
 *   映射为 OTel 稳定语义约定的 exception.type / exception.message /
 *   exception.stacktrace 属性，让分析方能按异常类名、消息检索
 *   （容器 stdout 里的多行堆栈做不到这点）；
 * - 导出失败一律吞掉：可观测性不得破坏业务日志，失败只丢弃这条日志。
 */
final class OtelLogHandler extends AbstractProcessingHandler
{
    /** 默认的 instrumentation scope 名（日志来源的标识） */
    public const DEFAULT_SCOPE = 'kuiper';

    public function __construct(
        private readonly LoggerProviderInterface $loggerProvider,
        int|string|Level $level = Level::Warning,
        bool $bubble = true,
        private readonly string $instrumentationScope = self::DEFAULT_SCOPE,
    ) {
        parent::__construct($level, $bubble);
    }

    /**
     * 写日志：任何异常都吞掉，不影响业务日志链路.
     */
    protected function write(LogRecord $record): void
    {
        try {
            $this->emit($record);
        } catch (\Throwable) {
            // 可观测性不能放大故障：LoggerProvider 已关闭、导出通道异常等
            // 情况一律静默丢弃这条日志，业务日志照常输出。
        }
    }

    /**
     * 转发一条日志到 OTel Logs 信号.
     */
    private function emit(LogRecord $record): void
    {
        $this->loggerProvider
            ->getLogger($this->instrumentationScope)
            ->logRecordBuilder()
            ->setTimestamp(self::toNanos($record->datetime))
            ->setSeverityNumber(self::severityNumber($record->level))
            ->setSeverityText($record->level->getName())
            ->setBody($this->body($record))
            ->setContext(Context::getCurrent())
            ->setAttributes($this->attributes($record))
            ->emit();
    }

    /**
     * 日志正文：handler 链上游格式化后的结果（去掉行尾换行）.
     */
    private function body(LogRecord $record): mixed
    {
        $formatted = $record->formatted;
        if (is_string($formatted)) {
            return rtrim($formatted, "\r\n");
        }

        return $formatted;
    }

    /**
     * 日志属性：channel、context/extra 的 JSON 摘要与异常的 semconv 结构化属性.
     *
     * context/extra 是业务自定义结构，直接展开成 attribute 会造成高基数与
     * 嵌套结构问题，统一压成 JSON 字符串。
     *
     * monolog 约定异常放在 context['exception']（\Throwable 实例）：识别到后
     * 提升为 exception.* 结构化属性，并从 JSON 摘要中剔除该键——exception.*
     * 优先于 context 摘要，避免同一异常在属性里出现两份（双份堆栈）。
     *
     * @return array<string, string>
     */
    private function attributes(LogRecord $record): array
    {
        $attributes = ['log.channel' => $record->channel];
        $context = $record->context;
        $exception = $context['exception'] ?? null;
        if ($exception instanceof \Throwable) {
            unset($context['exception']);
            $attributes += ExceptionAttributeMapper::attributes($exception);
        }
        if ([] !== $context) {
            $attributes['log.context'] = self::summarize($context);
        }
        if ([] !== $record->extra) {
            $attributes['log.extra'] = self::summarize($record->extra);
        }

        return $attributes;
    }

    /**
     * monolog 级别 → OTel SeverityNumber（复用 SDK 的 PSR-3 映射表）.
     */
    private static function severityNumber(Level $level): int
    {
        return PsrSeverityMapperInterface::SEVERITY_NUMBER[$level->toPsrLogLevel()] ?? Severity::INFO->value;
    }

    /**
     * 时间戳：DateTime → Unix 纳秒.
     */
    private static function toNanos(\DateTimeInterface $datetime): int
    {
        // 'U' 秒 + 'u' 微秒拼成 16 位整数后乘 1000 得纳秒；
        // 用字符串格式化避免 float 乘法丢精度。
        return (int) $datetime->format('Uu') * 1000;
    }

    /**
     * 结构化数据摘要：JSON 编码失败时退化为占位串，不抛异常.
     *
     * @param array<mixed> $data
     */
    private static function summarize(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return false === $json ? '[unserializable]' : $json;
    }
}
