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
 * 滑动窗口某一时刻的统计快照.
 */
class Snapshot
{
    /**
     * @param int $duration                总耗时（毫秒）
     * @param int $numberOfCalls           总调用次数
     * @param int $numberOfSlowCalls       慢调用次数
     * @param int $numberOfFailedCalls     失败次数
     * @param int $numberOfSlowFailedCalls 慢调用且失败的次数
     */
    public function __construct(
        private readonly int $duration,
        private readonly int $numberOfCalls,
        private readonly int $numberOfSlowCalls,
        private readonly int $numberOfFailedCalls,
        private readonly int $numberOfSlowFailedCalls,
    ) {
    }

    /**
     * 从累计聚合中生成快照.
     *
     * @param TotalAggregation $aggregation 累计聚合
     *
     * @return Snapshot 快照
     */
    public static function fromAggregation(TotalAggregation $aggregation): self
    {
        return new self(
            $aggregation->getTotalDuration(),
            $aggregation->getTotalNumberOfCalls(),
            $aggregation->getTotalNumberOfSlowCalls(),
            $aggregation->getTotalNumberOfFailedCalls(),
            $aggregation->getTotalNumberOfSlowFailedCalls()
        );
    }

    public function getDuration(): int
    {
        return $this->duration;
    }

    public function getNumberOfSlowCalls(): int
    {
        return $this->numberOfSlowCalls;
    }

    public function getNumberOfSlowFailedCalls(): int
    {
        return $this->numberOfSlowFailedCalls;
    }

    public function getNumberOfFailedCalls(): int
    {
        return $this->numberOfFailedCalls;
    }

    public function getNumberOfCalls(): int
    {
        return $this->numberOfCalls;
    }

    /**
     * 成功调用次数.
     *
     * @return int 调用总数减去失败次数
     */
    public function getNumberOfSuccessfulCalls(): int
    {
        return $this->numberOfCalls - $this->numberOfFailedCalls;
    }

    /**
     * 慢调用且成功的次数.
     *
     * @return int 慢调用次数减去慢失败次数
     */
    public function getNumberOfSlowSuccessfulCalls(): int
    {
        return $this->numberOfSlowCalls - $this->numberOfSlowFailedCalls;
    }

    /**
     * 返回一个全零快照.
     *
     * @return Snapshot 全零快照
     */
    public static function dummy(): Snapshot
    {
        /** @var self|null $dummy */
        static $dummy;
        if (null === $dummy) {
            $dummy = new self(0, 0, 0, 0, 0);
        }

        return $dummy;
    }
}
