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
 * 可手动推进的假时钟，仅用于测试.
 */
class MockClock implements Clock
{
    /**
     * 当前时间（毫秒）.
     */
    private int $time;

    public function __construct()
    {
        $this->time = (int) (microtime(true) * 1000);
    }

    /**
     * {@inheritDoc}
     */
    public function getEpochSecond(): int
    {
        return (int) ($this->time / 1000);
    }

    /**
     * {@inheritDoc}
     */
    public function getTimeInMillis(): int
    {
        return $this->time;
    }

    /**
     * {@inheritDoc}
     */
    public function sleep(int $millis): void
    {
        $this->time += $millis;
    }

    /**
     * 推进时钟（等价于 sleep，但语义上更明确是"时间流逝"）.
     *
     * @param int $millis 毫秒数
     */
    public function tick(int $millis): void
    {
        $this->time += $millis;
    }
}
