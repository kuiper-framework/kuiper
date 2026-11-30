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

namespace kuiper\otel;

use OpenTelemetry\API\Common\Time\SystemClock;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\Sampler\TraceIdRatioBasedSampler;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;

/**
 * OTel SDK Provider 构建器.
 *
 * 集中维护 TracerProvider / MeterProvider / Resource 的装配逻辑，
 * 构建失败时抛出可读异常，不做静默降级。
 */
final class ProviderFactory
{
    /** trace 批量导出的调度间隔（毫秒） */
    private const TRACE_SCHEDULE_DELAY_MS = 5000;

    public function createResource(TelemetryOptions $options): ResourceInfo
    {
        $attributes = [
            'service.name' => $options->getServiceName(),
        ];
        $serviceVersion = $options->getServiceVersion();
        if (null !== $serviceVersion && '' !== $serviceVersion) {
            $attributes['service.version'] = $serviceVersion;
        }

        return ResourceInfoFactory::defaultResource()->merge(
            ResourceInfo::create(Attributes::create($attributes))
        );
    }

    /**
     * 构建 MeterProvider；返回的 pipeline 里带 reader，
     * 由 MetricScheduler 按导出间隔驱动 collect.
     */
    public function createMeterPipeline(TelemetryOptions $options, ResourceInfo $resource): MetricPipeline
    {
        $exporterFactory = new OtlpExporterFactory($options);
        $reader = new ExportingReader($exporterFactory->createMetricExporter());
        try {
            $provider = MeterProvider::builder()
                ->setResource($resource)
                ->addReader($reader)
                ->build();
        } catch (\Throwable $e) {
            throw new OtelException('创建 MeterProvider 失败: '.$e->getMessage(), 0, $e);
        }

        return new MetricPipeline($provider, $reader);
    }

    public function createTracerProvider(
        TelemetryOptions $options,
        ResourceInfo $resource,
        ?MeterProviderInterface $meterProvider = null,
    ): TracerProviderInterface {
        $exporterFactory = new OtlpExporterFactory($options);
        try {
            $processor = new BatchSpanProcessor(
                $exporterFactory->createSpanExporter(),
                SystemClock::create(),
                scheduledDelayMillis: self::TRACE_SCHEDULE_DELAY_MS,
            );
            $builder = TracerProvider::builder()
                ->addSpanProcessor($processor)
                ->setResource($resource)
                ->setSampler(new ParentBased(new TraceIdRatioBasedSampler($options->getSamplerArg())));
            if (null !== $meterProvider) {
                $builder = $builder->setMeterProvider($meterProvider);
            }

            return $builder->build();
        } catch (\Throwable $e) {
            throw new OtelException('创建 TracerProvider 失败: '.$e->getMessage(), 0, $e);
        }
    }
}
