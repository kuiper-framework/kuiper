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
 * 时钟抽象.
 *
 * 弹性组件（熔断器滑动窗口、重试退避）全部依赖该接口取时间，
 * 以便在测试中用 {@see MockClock} 替换真实时间。
 */
interface Clock
{
    /**
     * 获取当前时间戳（秒）.
     */
    public function getEpochSecond(): int;

    /**
     * 获取当前时间戳（毫秒）.
     */
    public function getTimeInMillis(): int;

    /**
     * 休眠指定的毫秒数.
     *
     * @param int $millis 毫秒数
     */
    public function sleep(int $millis): void;
}
