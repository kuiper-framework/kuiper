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
 * 熔断器状态机接口.
 */
interface CircuitBreakerState
{
    /**
     * 尝试获取调用许可.
     */
    public function tryAcquirePermission(): bool;

    /**
     * 获取调用许可，不允许时抛出异常.
     */
    public function acquirePermission(): void;

    /**
     * 释放调用许可.
     */
    public function releasePermission(): void;

    /**
     * 记录一次失败调用.
     */
    public function onError(int $duration, \Exception $exception): void;

    /**
     * 记录一次成功调用.
     */
    public function onSuccess(int $duration): void;

    /**
     * 当前状态已经尝试的次数.
     */
    public function attempts(): int;

    /**
     * 当前状态.
     */
    public function getState(): State;
}
