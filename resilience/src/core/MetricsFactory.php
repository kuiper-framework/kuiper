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
 * 滑动窗口指标工厂.
 */
interface MetricsFactory
{
    /**
     * 创建（或复用）一个滑动窗口指标.
     *
     * @param string          $name       指标名称
     * @param SlideWindowType $type       窗口类型
     * @param int             $windowSize 窗口大小（计数型为次数，时间型为秒数）
     *
     * @return Metrics 指标实例
     */
    public function create(string $name, SlideWindowType $type, int $windowSize): Metrics;
}
