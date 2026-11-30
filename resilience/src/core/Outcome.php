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
}
