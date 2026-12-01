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
 * 基于系统时间的时钟实现.
 *
 * sleep() 使用 usleep 阻塞当前进程，只适用于非协程环境；
 * Swoole 协程服务请注入 {@see SwooleCoroutineClock}，避免一次退避重试
 * 卡住同一 worker 上的所有协程。
 */
class SimpleClock implements Clock
{
    public function getEpochSecond(): int
    {
        return time();
    }

    public function getTimeInMillis(): int
    {
        return (int) (microtime(true) * 1000);
    }

    public function sleep(int $millis): void
    {
        usleep($millis * 1000);
    }
}
