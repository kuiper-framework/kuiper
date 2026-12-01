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

namespace kuiper\rpc;

/**
 * JSON-RPC 2.0 预定义错误码.
 */
enum JsonRpcErrorCode: int
{
    case PARSE_ERROR = -32700;
    case INVALID_REQUEST = -32600;
    case METHOD_NOT_FOUND = -32601;
    case INVALID_PARAMS = -32602;
    case INTERNAL_ERROR = -32603;

    // -32000 ~ -32099 为 JSON-RPC 2.0 规范保留给服务器自定义错误的区间，
    // 限流/认证失败不应混入 INTERNAL_ERROR，否则客户端无法区分退避策略
    case RATE_LIMITED = -32001;
    case UNAUTHORIZED = -32002;
}
