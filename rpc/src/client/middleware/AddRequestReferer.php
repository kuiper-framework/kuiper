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

namespace kuiper\rpc\client\middleware;

use kuiper\rpc\message\RpcContext;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;

class AddRequestReferer implements MiddlewareInterface
{
    public function process(RpcRequestInterface $request, RpcRequestHandlerInterface $handler): RpcResponseInterface
    {
        $traceId = $request->getAttribute(RpcContext::TRACE_ID) ?? $this->generateTraceId();
        $spanId = $request->getAttribute(RpcContext::SPAN_ID) ?? $this->generateSpanId();
        $request = $request->withAttribute(RpcContext::TRACE_ID, $traceId)
                           ->withAttribute(RpcContext::SPAN_ID, $spanId);

        return $handler->handle($request);
    }

    private function generateTraceId(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function generateSpanId(): string
    {
        return bin2hex(random_bytes(8));
    }
}
