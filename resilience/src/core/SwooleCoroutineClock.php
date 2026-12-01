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
 * 基于 Swoole 协程的时钟.
 *
 * sleep() 让出当前协程，而不是像 {@see SimpleClock} 那样用 usleep 阻塞
 * 整个 worker。仅在 Swoole 协程上下文中才调用 Coroutine::sleep()，
 * 否则回退到 usleep，避免 "API must be called in coroutine" 错误。
 */
class SwooleCoroutineClock implements Clock
{
    public function __construct()
    {
        if (!class_exists(\Swoole\Coroutine::class)) {
            throw new \RuntimeException('Swoole extension is required to use '.self::class);
        }
    }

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
        if (\Swoole\Coroutine::getCid() > 0) {
            \Swoole\Coroutine::sleep($millis / 1000);

            return;
        }

        usleep($millis * 1000);
    }
}
