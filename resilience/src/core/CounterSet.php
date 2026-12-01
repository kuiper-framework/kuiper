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
 * 滑动窗口统计使用的五个计数器集合.
 *
 * 计数器的命名方案（`.duration/.slow_calls/.slow_failed_calls/.failed_calls/.calls`）
 * 集中在 {@see self::create()} 一处定义，避免两个窗口实现各自手写列表漂移。
 */
class CounterSet
{
    public function __construct(
        public readonly Counter $totalDuration,
        public readonly Counter $totalNumberOfSlowCalls,
        public readonly Counter $totalNumberOfSlowFailedCalls,
        public readonly Counter $totalNumberOfFailedCalls,
        public readonly Counter $totalNumberOfCalls,
    ) {
    }

    /**
     * 按 `$prefix.<后缀>` 命名创建一组计数器.
     */
    public static function create(CounterFactory $factory, string $prefix): self
    {
        return new self(
            $factory->create($prefix.'.duration'),
            $factory->create($prefix.'.slow_calls'),
            $factory->create($prefix.'.slow_failed_calls'),
            $factory->create($prefix.'.failed_calls'),
            $factory->create($prefix.'.calls')
        );
    }
}
