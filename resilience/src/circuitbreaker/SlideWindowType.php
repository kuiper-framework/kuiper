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
 * 滑动窗口类型.
 */
enum SlideWindowType
{
    /**
     * 基于时间的滑动窗口，窗口大小单位为秒.
     */
    case TIME_BASED;

    /**
     * 基于调用次数的滑动窗口，窗口大小为调用次数.
     */
    case COUNT_BASED;
}
