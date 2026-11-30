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

use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use OpenTelemetry\SDK\Metrics\MetricReaderInterface;

/**
 * MeterProvider 与其驱动的导出 reader 的组合.
 *
 * 应用侧只持有 provider；MetricScheduler 通过 reader 触发周期导出，
 * 二者必须来自同一次构建。
 */
final class MetricPipeline
{
    public function __construct(
        public readonly MeterProviderInterface $meterProvider,
        public readonly MetricReaderInterface $metricReader,
    ) {
    }
}
