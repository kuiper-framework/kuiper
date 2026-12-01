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

namespace kuiper\rpc\middleware;

/**
 * AccessLog 中间件的日志字段名（客户端与服务端保持一致的单一事实来源）.
 */
final class AccessLogField
{
    public const SERVICE = 'service';

    public const METHOD = 'method';

    public const TOTAL_DURATION_MS = 'total_duration_ms';

    public const SUCCESS = 'success';
}
