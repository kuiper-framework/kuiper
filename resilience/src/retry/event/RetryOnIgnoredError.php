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

namespace kuiper\resilience\retry\event;

use kuiper\resilience\retry\Retry;

/**
 * 调用抛出的异常不属于重试类型，直接抛出不做重试.
 */
class RetryOnIgnoredError
{
    public function __construct(
        private readonly Retry $retry,
        private readonly \Throwable $exception,
    ) {
    }

    /**
     * 触发事件的重试器.
     */
    public function getRetry(): Retry
    {
        return $this->retry;
    }

    /**
     * 被忽略（不重试）的异常.
     */
    public function getException(): \Throwable
    {
        return $this->exception;
    }
}
