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
 * 全窗口累计聚合.
 */
class TotalAggregation extends AbstractAggregation
{
    /**
     * 把一个时间桶的统计量累加进来.
     *
     * @param EphemeralMeasure $bucket 时间桶
     */
    public function aggregate(EphemeralMeasure $bucket): void
    {
        $this->counters->totalDuration->increment($bucket->getTotalDuration());
        $this->counters->totalNumberOfSlowCalls->increment($bucket->getTotalNumberOfSlowCalls());
        $this->counters->totalNumberOfSlowFailedCalls->increment($bucket->getTotalNumberOfSlowFailedCalls());
        $this->counters->totalNumberOfFailedCalls->increment($bucket->getTotalNumberOfFailedCalls());
        $this->counters->totalNumberOfCalls->increment($bucket->getTotalNumberOfCalls());
    }
}
