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

namespace kuiper\resilience\retry;

/**
 * 重试器.
 *
 * 将一个可能失败的调用包装成带重试能力的调用，重试之间的等待由 {@see \kuiper\resilience\core\Clock}
 * 负责，从而在 Swoole 协程环境下可以替换为协程 sleep。
 */
interface Retry
{
    /**
     * 重试器的名称.
     */
    public function getName(): string;

    /**
     * 创建一个带重试能力的可调用对象.
     *
     * @param callable $call 原始调用
     *
     * @return callable
     */
    public function decorate(callable $call): callable;

    /**
     * 执行调用，失败时按照配置重试.
     *
     * @param callable $call    原始调用
     * @param mixed    ...$args 调用参数
     *
     * @return mixed
     */
    public function call(callable $call, ...$args): mixed;

    /**
     * 获取最近一次调用（以及历史累计）的统计指标.
     */
    public function getMetrics(): RetryMetrics;
}
