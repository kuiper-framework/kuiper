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
use kuiper\otel\log\OtelLogHandler;
use kuiper\otel\RunsInCoroutine;
use Monolog\Level;
use Monolog\LogRecord;
use OpenTelemetry\API\Common\Time\SystemClock;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\LoggerProviderInterface;
use OpenTelemetry\SDK\Logs\Processor\BatchLogRecordProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * OtelLogHandler：Monolog 日志 → OTel LogRecord 的转换.
 *
 * 用 SDK 的内存导出器承接，不发送任何网络请求。
 */
class OtelLogHandlerTest extends TestCase
{
    use RunsInCoroutine;

    private InMemoryExporter $exporter;

    private LoggerProviderInterface $provider;

    protected function setUp(): void
    {
        $this->exporter = new InMemoryExporter();
        $this->provider = LoggerProvider::builder()
            ->addLogRecordProcessor(new BatchLogRecordProcessor($this->exporter, SystemClock::create()))
            ->build();
    }

    /**
     * monolog 级别 → OTel SeverityNumber（SDK 的 PSR-3 映射表）.
     */
    #[DataProvider('severityProvider')]
    public function testSeverityIsMappedToOtelSeverityNumber(Level $level, int $expected, string $expectedText): void
    {
        $handler = new OtelLogHandler($this->provider, Level::Debug);

        $handler->handle($this->record($level, 'message'));
        $this->provider->forceFlush();

        $records = $this->exporter->getStorage();
        $this->assertCount(1, $records);
        $this->assertSame($expected, $records[0]->getSeverityNumber());
        $this->assertSame($expectedText, $records[0]->getSeverityText());
    }

    /**
     * @return iterable<string, array{Level, int, string}>
     */
    public static function severityProvider(): iterable
    {
        yield 'debug' => [Level::Debug, 5, 'DEBUG'];
        yield 'info' => [Level::Info, 9, 'INFO'];
        yield 'notice' => [Level::Notice, 10, 'NOTICE'];
        yield 'warning' => [Level::Warning, 13, 'WARNING'];
        yield 'error' => [Level::Error, 17, 'ERROR'];
        yield 'critical' => [Level::Critical, 18, 'CRITICAL'];
        yield 'alert' => [Level::Alert, 21, 'ALERT'];
        yield 'emergency' => [Level::Emergency, 22, 'EMERGENCY'];
    }

    public function testBodyAndAttributesAreFilled(): void
    {
        $handler = new OtelLogHandler($this->provider);

        $handler->handle($this->record(Level::Error, '订单创建失败', ['order_id' => 42], ['cid' => 7]));
        $this->provider->forceFlush();

        $records = $this->exporter->getStorage();
        $this->assertCount(1, $records);
        $record = $records[0];

        $body = $record->getBody();
        $this->assertIsString($body);
        $this->assertStringContainsString('订单创建失败', $body);
        // 行尾换行不应进 body
        $this->assertStringEndsNotWith("\n", $body);

        $attributes = $record->getAttributes()->toArray();
        $this->assertSame('app', $attributes['log.channel'] ?? null);
        $this->assertSame('{"order_id":42}', $attributes['log.context'] ?? null);
        $this->assertSame('{"cid":7}', $attributes['log.extra'] ?? null);
    }

    public function testEmptyContextAndExtraAreOmitted(): void
    {
        $handler = new OtelLogHandler($this->provider);

        $handler->handle($this->record(Level::Warning, 'plain'));
        $this->provider->forceFlush();

        $attributes = $this->exporter->getStorage()[0]->getAttributes()->toArray();
        $this->assertArrayNotHasKey('log.context', $attributes);
        $this->assertArrayNotHasKey('log.extra', $attributes);
    }

    /**
     * context['exception']（monolog 约定的 Throwable）映射为 OTel semconv 的
     * exception.type / exception.message / exception.stacktrace 结构化属性.
     */
    public function testExceptionContextBecomesSemconvAttributes(): void
    {
        $handler = new OtelLogHandler($this->provider);
        // 在独立函数里抛出（真实场景中异常都产生于调用链深处），
        // 堆栈文本里才会包含抛出位置的文件与行号
        $exception = self::throwRuntimeException('boom message');

        $handler->handle($this->record(Level::Error, '订单创建失败', ['exception' => $exception]));
        $this->provider->forceFlush();

        $attributes = $this->exporter->getStorage()[0]->getAttributes()->toArray();
        $this->assertSame(\RuntimeException::class, $attributes['exception.type']);
        $this->assertSame('boom message', $attributes['exception.message']);
        // getTraceAsString 的完整多行堆栈放进单属性值（不拆行、不换格式）
        $this->assertSame($exception->getTraceAsString(), $attributes['exception.stacktrace']);
        $this->assertStringContainsString('OtelLogHandlerTest.php', $attributes['exception.stacktrace']);
    }

    /**
     * 识别到 exception 后，log.context 的 JSON 摘要不再包含 exception 键
     * （exception.* 属性优先，避免双份堆栈）.
     */
    public function testExceptionIsRemovedFromLogContextSummary(): void
    {
        $handler = new OtelLogHandler($this->provider);

        $handler->handle($this->record(Level::Error, '订单创建失败', [
            'exception' => new \RuntimeException('boom'),
            'order_id' => 42,
        ]));
        $this->provider->forceFlush();

        $attributes = $this->exporter->getStorage()[0]->getAttributes()->toArray();
        $this->assertSame('{"order_id":42}', $attributes['log.context']);
        $this->assertSame(\RuntimeException::class, $attributes['exception.type']);
    }

    /**
     * context 里只有 exception 时，剔除后不再产生空壳的 log.context 属性.
     */
    public function testContextWithOnlyExceptionOmitsLogContext(): void
    {
        $handler = new OtelLogHandler($this->provider);

        $handler->handle($this->record(Level::Error, '订单创建失败', [
            'exception' => new \RuntimeException('boom'),
        ]));
        $this->provider->forceFlush();

        $attributes = $this->exporter->getStorage()[0]->getAttributes()->toArray();
        $this->assertArrayNotHasKey('log.context', $attributes);
        $this->assertArrayHasKey('exception.type', $attributes);
    }

    /**
     * 没有 exception 时不应出现任何 exception.* 属性；context['exception']
     * 不是 Throwable（写错类型）时保持原样进 JSON 摘要.
     */
    public function testNonThrowableExceptionValueStaysInContextSummary(): void
    {
        $handler = new OtelLogHandler($this->provider);

        $handler->handle($this->record(Level::Error, 'message', ['exception' => 'not-a-throwable']));
        $this->provider->forceFlush();

        $attributes = $this->exporter->getStorage()[0]->getAttributes()->toArray();
        $this->assertArrayNotHasKey('exception.type', $attributes);
        $this->assertArrayNotHasKey('exception.message', $attributes);
        $this->assertArrayNotHasKey('exception.stacktrace', $attributes);
        $this->assertSame('{"exception":"not-a-throwable"}', $attributes['log.context']);
    }

    /**
     * previous 异常链展开为序号属性 exception.previous.<N>.{type,message,stacktrace}.
     */
    public function testPreviousChainIsRecordedWithIndexedAttributes(): void
    {
        $handler = new OtelLogHandler($this->provider);
        $root = new \RuntimeException('root cause');
        $middle = new \LogicException('middle failure', 0, $root);
        $exception = new \DomainException('top failure', 0, $middle);

        $handler->handle($this->record(Level::Error, 'wrapped', ['exception' => $exception]));
        $this->provider->forceFlush();

        $attributes = $this->exporter->getStorage()[0]->getAttributes()->toArray();
        $this->assertSame(\DomainException::class, $attributes['exception.type']);
        $this->assertSame(\LogicException::class, $attributes['exception.previous.0.type']);
        $this->assertSame('middle failure', $attributes['exception.previous.0.message']);
        $this->assertSame(\RuntimeException::class, $attributes['exception.previous.1.type']);
        $this->assertSame('root cause', $attributes['exception.previous.1.message']);
        $this->assertSame($root->getTraceAsString(), $attributes['exception.previous.1.stacktrace']);
        // 链到根为止
        $this->assertArrayNotHasKey('exception.previous.2.type', $attributes);
    }

    /**
     * previous 链超过深度上限（5 级）时截断：只保留最内 5 级.
     */
    public function testPreviousChainBeyondDepthLimitIsDropped(): void
    {
        $handler = new OtelLogHandler($this->provider);
        $exception = new \RuntimeException('level-0');
        for ($i = 1; $i <= 7; ++$i) {
            $exception = new \LogicException("level-$i", 0, $exception);
        }

        $handler->handle($this->record(Level::Error, 'deep chain', ['exception' => $exception]));
        $this->provider->forceFlush();

        $attributes = $this->exporter->getStorage()[0]->getAttributes()->toArray();
        // exception.type 是最外层，previous.<N> 从它的直接 cause 开始
        $this->assertSame(\LogicException::class, $attributes['exception.type']);
        $this->assertSame('level-6', $attributes['exception.previous.0.message']);
        $this->assertSame('level-2', $attributes['exception.previous.4.message']);
        $this->assertArrayNotHasKey('exception.previous.5.type', $attributes);
        $this->assertArrayNotHasKey('exception.previous.6.type', $attributes);
    }

    /**
     * 超长异常消息按 8KB 截断并追加 ...[truncated] 标记（堆栈截断的
     * 字节边界与 UTF-8 完整性由 ExceptionAttributeMapperTest 单独验证，
     * 造真实超长堆栈需要深递归，在 xdebug 下会撞嵌套深度限制）.
     */
    public function testLongExceptionMessageIsTruncated(): void
    {
        $handler = new OtelLogHandler($this->provider);
        $exception = self::throwRuntimeException(str_repeat('订单失败：', 2000)); // 30000 字节

        $handler->handle($this->record(Level::Error, 'long', ['exception' => $exception]));
        $this->provider->forceFlush();

        $attributes = $this->exporter->getStorage()[0]->getAttributes()->toArray();
        $this->assertLessThanOrEqual(ExceptionAttributeMapper::MAX_ATTRIBUTE_BYTES, \strlen($attributes['exception.message']));
        $this->assertStringEndsWith('...[truncated]', $attributes['exception.message']);
        $this->assertTrue(mb_check_encoding($attributes['exception.message'], 'UTF-8'));
    }

    /**
     * 异常属性不影响 severity 映射：带 exception 的 error 仍是 SeverityNumber 17.
     */
    public function testSeverityMappingIsUnaffectedByException(): void
    {
        $handler = new OtelLogHandler($this->provider);

        $handler->handle($this->record(Level::Error, '订单创建失败', [
            'exception' => new \RuntimeException('boom'),
        ]));
        $this->provider->forceFlush();

        $record = $this->exporter->getStorage()[0];
        $this->assertSame(17, $record->getSeverityNumber());
        $this->assertSame('ERROR', $record->getSeverityText());
    }

    public function testTimestampIsExportedInNanoseconds(): void
    {
        $datetime = new \DateTimeImmutable('2026-12-04 10:00:00.123456');
        $handler = new OtelLogHandler($this->provider);

        $handler->handle($this->record(Level::Warning, 'message', [], [], $datetime));
        $this->provider->forceFlush();

        $timestamp = $this->exporter->getStorage()[0]->getTimestamp();
        $this->assertNotNull($timestamp);
        $this->assertSame($datetime->getTimestamp() * 1_000_000_000 + 123_456_000, $timestamp);
    }

    /**
     * 当前 span 上下文要挂到日志上（导出为 trace_id / span_id / trace_flags）.
     */
    public function testCurrentSpanContextIsAttachedToTheRecord(): void
    {
        $handler = new OtelLogHandler($this->provider);
        $spanContext = SpanContext::create(
            '0af7651916cd43dd8448eb211c80319c',
            'b7ad6b7169203331',
            TraceFlags::SAMPLED
        );
        $scope = Span::wrap($spanContext)->activate();

        try {
            $handler->handle($this->record(Level::Warning, 'with trace'));
        } finally {
            $scope->detach();
        }
        $this->provider->forceFlush();

        $attached = $this->exporter->getStorage()[0]->getSpanContext();
        $this->assertNotNull($attached);
        $this->assertSame('0af7651916cd43dd8448eb211c80319c', $attached->getTraceId());
        $this->assertSame('b7ad6b7169203331', $attached->getSpanId());
        $this->assertTrue($attached->isSampled());
    }

    public function testRecordsBelowTheConfiguredLevelAreDropped(): void
    {
        $handler = new OtelLogHandler($this->provider, Level::Warning);

        // handle() 返回 false 表示继续冒泡，写入与否以导出内容为准
        $handler->handle($this->record(Level::Info, 'ignored'));
        $handler->handle($this->record(Level::Warning, 'kept'));
        $this->provider->forceFlush();

        $records = $this->exporter->getStorage();
        $this->assertCount(1, $records);
        $this->assertStringContainsString('kept', (string) $records[0]->getBody());
    }

    /**
     * 默认级别是 warning：info 级别的日志不进 OTel.
     */
    public function testDefaultLevelIsWarning(): void
    {
        $handler = new OtelLogHandler($this->provider);

        $handler->handle($this->record(Level::Info, 'ignored'));
        $handler->handle($this->record(Level::Error, 'kept'));
        $this->provider->forceFlush();

        $records = $this->exporter->getStorage();
        $this->assertCount(1, $records);
        $this->assertStringContainsString('kept', (string) $records[0]->getBody());
    }

    /**
     * 协程内写日志同样能落到 OTel（协程形态下 handler 不得抛异常）.
     */
    #[RequiresPhpExtension('swoole')]
    public function testLoggingInsideCoroutineIsExported(): void
    {
        $this->runInCoroutine(function (): void {
            $handler = new OtelLogHandler($this->provider);
            $handler->handle($this->record(Level::Error, 'in coroutine'));
        });

        $this->provider->forceFlush();

        $this->assertCount(1, $this->exporter->getStorage());
    }

    /**
     * 导出失败不能影响业务日志：写日志不抛异常.
     */
    public function testExportFailureDoesNotBreakTheLogCall(): void
    {
        $provider = new class implements LoggerProviderInterface {
            public function getLogger(
                string $name,
                ?string $version = null,
                ?string $schemaUrl = null,
                iterable $attributes = [],
            ): \OpenTelemetry\API\Logs\LoggerInterface {
                throw new \RuntimeException('logs provider is down');
            }

            public function shutdown(): bool
            {
                return true;
            }

            public function forceFlush(): bool
            {
                return true;
            }

            public function updateConfigurator(\OpenTelemetry\SDK\Common\InstrumentationScope\Configurator $configurator): void
            {
            }
        };

        $handler = new OtelLogHandler($provider);

        $handler->handle($this->record(Level::Error, 'boom'));
        // 未抛出即通过
        $this->assertTrue(true);
    }

    /**
     * @param array<mixed> $context
     * @param array<mixed> $extra
     */
    private function record(
        Level $level,
        string $message,
        array $context = [],
        array $extra = [],
        ?\DateTimeImmutable $datetime = null,
    ): LogRecord {
        return new LogRecord(
            $datetime ?? new \DateTimeImmutable(),
            'app',
            $level,
            $message,
            $context,
            $extra
        );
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
