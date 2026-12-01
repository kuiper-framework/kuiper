<?php

declare(strict_types=1);

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace kuiper\web\ratelimit;

/**
 * 滑动窗口速率限制器.
 *
 * @deprecated 实现的是固定窗口而非滑动窗口，为修正名实不符已改名为
 *             {@see FixedWindowRateLimiter}，行为与本类完全一致。
 *             请改用 FixedWindowRateLimiter；本类仅保留兼容，未来版本移除。
 */
class SlidingWindowRateLimiter extends FixedWindowRateLimiter
{
}
