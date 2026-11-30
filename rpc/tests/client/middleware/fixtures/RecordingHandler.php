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

namespace kuiper\rpc\client\middleware\fixtures;

use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\RpcRequestHandlerInterface;

/**
 * 记录收到的请求的测试用 RPC 请求处理器.
 */
class RecordingHandler implements RpcRequestHandlerInterface
{
    public ?RpcRequestInterface $request = null;

    /**
     * @var (\Closure(RpcRequestInterface): RpcResponseInterface)|null
     */
    private ?\Closure $handler;

    /**
     * @param (\Closure(RpcRequestInterface): RpcResponseInterface)|null $handler 自定义处理逻辑
     */
    public function __construct(?\Closure $handler = null)
    {
        $this->handler = $handler;
    }

    public function handle(RpcRequestInterface $request): RpcResponseInterface
    {
        $this->request = $request;

        if (null !== $this->handler) {
            return ($this->handler)($request);
        }

        return new RpcResponse($request, ['ok' => true]);
    }
}
