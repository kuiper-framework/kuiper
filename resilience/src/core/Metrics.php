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
 * 滑动窗口指标.
 */
interface Metrics
{
    /**
     * 记录一次调用.
     *
     * @param int     $duration 调用耗时（毫秒）
     * @param Outcome $outcome  调用结果
     *
     * @return Snapshot 当前窗口的快照
     */
    public function record(int $duration, Outcome $outcome): Snapshot;

    /**
     * 重置所有统计量.
     */
    public function reset(): void;

    /**
     * 返回当前窗口的快照.
     *
     * @return Snapshot 快照
     */
    public function getSnapshot(): Snapshot;

    /**
     * 返回窗口大小.
     *
     * @return int 窗口大小（计数型为次数，时间型为秒数）
     */
    public function getWindowSize(): int;

    /**
     * 返回窗口类型.
     *
     * @return SlideWindowType 窗口类型
     */
    public function getWindowType(): SlideWindowType;
}
