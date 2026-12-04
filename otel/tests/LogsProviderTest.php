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

use kuiper\otel\ProviderFactory;
use kuiper\otel\TelemetryOptions;
use kuiper\otel\test\RecordingLogsExporter;
use OpenTelemetry\API\Common\Time\SystemClock;
use OpenTelemetry\API\Logs\Severity;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\LoggerProviderInterface;
use OpenTelemetry\SDK\Logs\Processor\BatchLogRecordProcessor;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use PHPUnit\Framework\TestCase;

/**
 * logs 信号的 provider 装配与冲刷链路.
 *
 * 批量处理器的导出时机由 shutdown/flush 驱动（PHP 没有常驻定时线程），
 * 导出器用桩记录调用，断言「emit 不立即导出、shutdown 全量导出」。
 */
class LogsProviderTest extends TestCase
{
    /**
     * 批量处理器：emit 只入队，shutdown 时全量导出并调用 exporter 的 shutdown.
     */
    public function testBatchProcessorExportsPendingLogsOnShutdown(): void
    {
        $exporter = new RecordingLogsExporter();
        $provider = LoggerProvider::builder()
            ->addLogRecordProcessor(new BatchLogRecordProcessor($exporter, SystemClock::create()))
            ->build();

        $provider->getLogger('kuiper')->logRecordBuilder()
            ->setSeverityNumber(Severity::ERROR->value)
            ->setBody('boom')
            ->emit();
        $this->assertEmpty($exporter->exported, '批量模式下 emit 不应立即导出');

        $this->assertTrue($provider->shutdown());

        $this->assertCount(1, $exporter->exported);
        $this->assertTrue($exporter->shutdownCalled);
    }

    /**
     * ProviderFactory 构建的 LoggerProvider 可用（真装配，不发送数据）.
     */
    public function testProviderFactoryBuildsALoggerProvider(): void
    {
        $factory = new ProviderFactory();
        $options = TelemetryOptions::fromConfig(['enabled' => false, 'service_name' => 'demo']);

        $provider = $factory->createLoggerProvider($options, ResourceInfoFactory::emptyResource());

        $this->assertInstanceOf(LoggerProviderInterface::class, $provider);
        $this->assertTrue($provider->forceFlush());
    }

    /**
     * shutdown 后不再接收新日志（批量处理器关闭）.
     */
    public function testShutdownClosesTheProcessor(): void
    {
        $exporter = new RecordingLogsExporter();
        $provider = LoggerProvider::builder()
            ->addLogRecordProcessor(new BatchLogRecordProcessor($exporter, SystemClock::create()))
            ->build();
        $provider->shutdown();

        $provider->getLogger('kuiper')->logRecordBuilder()->setBody('late')->emit();
        // 批量处理器已关闭，forceFlush 返回 false
        $this->assertFalse($provider->forceFlush());

        $this->assertEmpty($exporter->exported, 'shutdown 后的日志应被丢弃');
    }
}
