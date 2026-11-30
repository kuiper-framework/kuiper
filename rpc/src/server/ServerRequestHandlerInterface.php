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

namespace kuiper\rpc\server;

use kuiper\rpc\RpcRequestHandlerInterface;

/**
 * 服务端请求处理器（保留以兼容已有类型声明）.
 */
interface ServerRequestHandlerInterface extends RpcRequestHandlerInterface
{
}
