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
 * 时间型滑动窗口中的单个秒级分片聚合.
 *
 * 额外记录了该分片对应的时间戳（秒），用于判断分片是否过期。
 */
class PartialAggregation extends AbstractAggregation
{
    /**
     * @param Counter $totalDuration                总耗时计数器
     * @param Counter $totalNumberOfSlowCalls       慢调用次数计数器
     * @param Counter $totalNumberOfSlowFailedCalls 慢失败次数计数器
     * @param Counter $totalNumberOfFailedCalls     失败次数计数器
     * @param Counter $totalNumberOfCalls           总调用次数计数器
     * @param Counter $epochSecond                  该分片对应的时间戳（秒）计数器
     */
    public function __construct(
        Counter $totalDuration,
        Counter $totalNumberOfSlowCalls,
        Counter $totalNumberOfSlowFailedCalls,
        Counter $totalNumberOfFailedCalls,
        Counter $totalNumberOfCalls,
        private readonly Counter $epochSecond,
    ) {
        parent::__construct($totalDuration, $totalNumberOfSlowCalls, $totalNumberOfSlowFailedCalls, $totalNumberOfFailedCalls, $totalNumberOfCalls);
    }

    /**
     * 该分片对应的时间戳（秒）.
     */
    public function getEpochSecond(): int
    {
        return $this->epochSecond->get();
    }

    /**
     * 设置该分片对应的时间戳（秒）.
     *
     * @param int $epochSecond 时间戳（秒）
     */
    public function setEpochSecond(int $epochSecond): void
    {
        $this->epochSecond->set($epochSecond);
    }
}
