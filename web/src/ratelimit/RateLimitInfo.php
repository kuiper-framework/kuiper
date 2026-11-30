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
 * 速率限制信息值对象.
 */
class RateLimitInfo
{
    public function __construct(
        private readonly bool $allowed,
        private readonly int $limit,
        private readonly int $remaining,
        private readonly int $reset,
    ) {
    }

    public function isAllowed(): bool
    {
        return $this->allowed;
    }

    public function getLimit(): int
    {
        return $this->limit;
    }

    public function getRemaining(): int
    {
        return $this->remaining;
    }

    public function getReset(): int
    {
        return $this->reset;
    }
}
