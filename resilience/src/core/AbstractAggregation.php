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

/**
 * 聚合统计基类：把调用结果累加到各个计数器上.
 */
abstract class AbstractAggregation
{
    /**
     * @param CounterSet $counters 滑动窗口统计计数器集合
     */
    public function __construct(
        protected readonly CounterSet $counters,
    ) {
    }

    /**
     * 记录一次调用.
     *
     * Outcome -> 计数器的映射规则集中在 {@see Outcome::isSlowCall()} /
     * {@see Outcome::isError()}，与 {@see EphemeralMeasure::record()} 保持同一口径。
     *
     * @param int     $duration 调用耗时（毫秒）
     * @param Outcome $outcome  调用结果
     */
    public function record(int $duration, Outcome $outcome): void
    {
        $this->counters->totalNumberOfCalls->increment();
        $this->counters->totalDuration->increment($duration);
        if ($outcome->isSlowCall()) {
            $this->counters->totalNumberOfSlowCalls->increment();
        }
        if ($outcome->isError()) {
            $this->counters->totalNumberOfFailedCalls->increment();
        }
        if ($outcome->isSlowCall() && $outcome->isError()) {
            $this->counters->totalNumberOfSlowFailedCalls->increment();
        }
    }

    /**
     * 重置所有统计量.
     */
    public function reset(): void
    {
        $this->counters->totalDuration->set(0);
        $this->counters->totalNumberOfSlowCalls->set(0);
        $this->counters->totalNumberOfSlowFailedCalls->set(0);
        $this->counters->totalNumberOfFailedCalls->set(0);
        $this->counters->totalNumberOfCalls->set(0);
    }

    public function getTotalDuration(): int
    {
        return $this->counters->totalDuration->get();
    }

    public function getTotalNumberOfSlowCalls(): int
    {
        return $this->counters->totalNumberOfSlowCalls->get();
    }

    public function getTotalNumberOfSlowFailedCalls(): int
    {
        return $this->counters->totalNumberOfSlowFailedCalls->get();
    }

    public function getTotalNumberOfFailedCalls(): int
    {
        return $this->counters->totalNumberOfFailedCalls->get();
    }

    public function getTotalNumberOfCalls(): int
    {
        return $this->counters->totalNumberOfCalls->get();
    }
}
