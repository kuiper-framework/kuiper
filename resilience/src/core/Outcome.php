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
 * 调用结果.
 */
enum Outcome
{
    /**
     * 成功.
     */
    case SUCCESS;

    /**
     * 失败.
     */
    case ERROR;

    /**
     * 慢调用但成功.
     */
    case SLOW_SUCCESS;

    /**
     * 慢调用且失败.
     */
    case SLOW_ERROR;

    /**
     * 是否计入慢调用统计（SLOW_SUCCESS / SLOW_ERROR）.
     */
    public function isSlowCall(): bool
    {
        return self::SLOW_SUCCESS === $this || self::SLOW_ERROR === $this;
    }

    /**
     * 是否计入失败统计（ERROR / SLOW_ERROR）.
     */
    public function isError(): bool
    {
        return self::ERROR === $this || self::SLOW_ERROR === $this;
    }
}
