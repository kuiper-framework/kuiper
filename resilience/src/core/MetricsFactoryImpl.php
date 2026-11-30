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

namespace kuiper\resilience\core;

use kuiper\resilience\circuitbreaker\SlideWindowType;

/**
 * 滑动窗口指标工厂实现：按名称缓存实例，窗口类型或大小变化时重建.
 */
class MetricsFactoryImpl implements MetricsFactory
{
    /**
     * 已创建的指标.
     *
     * @var array<string, array{type: SlideWindowType, size: int, metrics: Metrics}>
     */
    private array $metrics = [];

    /**
     * @param Clock          $clock          时钟
     * @param CounterFactory $counterFactory 计数器工厂
     */
    public function __construct(
        private readonly Clock $clock,
        private readonly CounterFactory $counterFactory,
    ) {
    }

    public function create(string $name, SlideWindowType $type, int $windowSize): Metrics
    {
        if (isset($this->metrics[$name])) {
            if ($this->metrics[$name]['type'] !== $type || $this->metrics[$name]['size'] !== $windowSize) {
                unset($this->metrics[$name]);
            } else {
                return $this->metrics[$name]['metrics'];
            }
        }
        if (SlideWindowType::COUNT_BASED === $type) {
            $metrics = new FixedSizeSlidingWindowMetrics($name, $windowSize, $this->counterFactory);
        } else {
            $metrics = new SlidingTimeWindowMetrics($name, $windowSize, $this->clock, $this->counterFactory);
        }
        $this->metrics[$name] = [
            'type' => $type,
            'size' => $windowSize,
            'metrics' => $metrics,
        ];

        return $metrics;
    }
}
