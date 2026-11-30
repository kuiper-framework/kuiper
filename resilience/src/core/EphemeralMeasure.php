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
 * 临时统计量：用于计算"新增统计量 - 被淘汰分片统计量"的增量.
 */
class EphemeralMeasure
{
    /**
     * 总耗时（毫秒）.
     */
    protected int $totalDuration = 0;

    /**
     * 慢调用次数.
     */
    protected int $totalNumberOfSlowCalls = 0;

    /**
     * 慢调用且失败的次数.
     */
    protected int $totalNumberOfSlowFailedCalls = 0;

    /**
     * 失败次数.
     */
    protected int $totalNumberOfFailedCalls = 0;

    /**
     * 总调用次数.
     */
    protected int $totalNumberOfCalls = 0;

    /**
     * 记录一次调用.
     *
     * @param int     $duration 调用耗时（毫秒）
     * @param Outcome $outcome  调用结果
     */
    public function record(int $duration, Outcome $outcome): void
    {
        ++$this->totalNumberOfCalls;
        $this->totalDuration += $duration;
        switch ($outcome) {
            case Outcome::SLOW_SUCCESS:
                $this->totalNumberOfSlowCalls++;
                break;

            case Outcome::SLOW_ERROR:
                $this->totalNumberOfSlowCalls++;
                ++$this->totalNumberOfFailedCalls;
                ++$this->totalNumberOfSlowFailedCalls;
                break;

            case Outcome::ERROR:
                $this->totalNumberOfFailedCalls++;
                break;
            default:
                // pass
        }
    }

    /**
     * 清空统计量.
     */
    public function reset(): void
    {
        $this->totalDuration = 0;
        $this->totalNumberOfSlowCalls = 0;
        $this->totalNumberOfSlowFailedCalls = 0;
        $this->totalNumberOfFailedCalls = 0;
        $this->totalNumberOfCalls = 0;
    }

    /**
     * 减去一个分片的统计量.
     *
     * @param AbstractAggregation $bucket 被淘汰的分片
     */
    public function remove(AbstractAggregation $bucket): void
    {
        $this->totalDuration -= $bucket->getTotalDuration();
        $this->totalNumberOfSlowCalls -= $bucket->getTotalNumberOfSlowCalls();
        $this->totalNumberOfSlowFailedCalls -= $bucket->getTotalNumberOfSlowFailedCalls();
        $this->totalNumberOfFailedCalls -= $bucket->getTotalNumberOfFailedCalls();
        $this->totalNumberOfCalls -= $bucket->getTotalNumberOfCalls();
    }

    public function getTotalDuration(): int
    {
        return $this->totalDuration;
    }

    public function getTotalNumberOfSlowCalls(): int
    {
        return $this->totalNumberOfSlowCalls;
    }

    public function getTotalNumberOfSlowFailedCalls(): int
    {
        return $this->totalNumberOfSlowFailedCalls;
    }

    public function getTotalNumberOfFailedCalls(): int
    {
        return $this->totalNumberOfFailedCalls;
    }

    public function getTotalNumberOfCalls(): int
    {
        return $this->totalNumberOfCalls;
    }
}
