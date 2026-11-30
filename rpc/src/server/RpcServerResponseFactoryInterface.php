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

use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;

interface RpcServerResponseFactoryInterface
{
    public function createResponse(RpcRequestInterface $request, mixed $result): RpcResponseInterface;

    /**
     * 用 [返回值, ...out 参数] 的全部结果创建响应（TARS 多输出参数协议）.
     *
     * @param array<int|string, mixed> $results
     */
    public function createResultResponse(RpcRequestInterface $request, array $results): RpcResponseInterface;

    public function createErrorResponse(RpcRequestInterface $request, \Throwable $error): RpcResponseInterface;
}
