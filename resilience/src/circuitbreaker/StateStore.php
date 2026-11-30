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

namespace kuiper\resilience\circuitbreaker;

/**
 * 熔断器状态存储接口.
 */
interface StateStore
{
    /**
     * 读取指定熔断器的状态.
     */
    public function getState(string $name): State;

    /**
     * 写入指定熔断器的状态.
     */
    public function setState(string $name, State $state): void;

    /**
     * 读取指定熔断器进入 OPEN 状态的时间戳（毫秒），未处于 OPEN 状态时返回 0.
     */
    public function getOpenAt(string $name): int;

    /**
     * 清除指定熔断器的状态.
     */
    public function clear(string $name): void;
}
