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

use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\RpcRequestHandlerInterface;

class MiddlewareStack implements RpcRequestHandlerInterface
{
    /**
     * @param MiddlewareInterface[] $middlewares
     */
    public function __construct(
        private readonly array $middlewares,
        private readonly RpcRequestHandlerInterface $finalHandler,
    ) {
    }

    public function handle(RpcRequestInterface $request): RpcResponseInterface
    {
        return $this->callNext($request, 0);
    }

    private function callNext(RpcRequestInterface $request, int $index): RpcResponseInterface
    {
        if (!isset($this->middlewares[$index])) {
            return $this->finalHandler->handle($request);
        }
        $handler = new DelegateRequestHandler(fn ($req) => $this->callNext($req, $index + 1));

        return $this->middlewares[$index]->process($request, $handler);
    }
}
