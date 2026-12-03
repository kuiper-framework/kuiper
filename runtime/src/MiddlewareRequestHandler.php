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

namespace kuiper\runtime;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 把 PSR-15 中间件适配成请求处理器.
 *
 * Slim App 的中间件栈只覆盖走 web handler 的请求；经 MappedRequestHandler
 * 按路径/端口分发出去的分支（如 JSON-RPC 的 /rpc）绕过 Slim，无法复用挂载在
 * web 中间件链上的 PSR-15 中间件（典型：web 的 AccessLog 访问日志）。
 *
 * 适配器让中间件能以 handler 形式套在任意 PSR-15 handler 外层：
 * handle() 即调用 middleware->process($request, $inner)。
 */
final class MiddlewareRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly MiddlewareInterface $middleware,
        private readonly RequestHandlerInterface $handler,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->middleware->process($request, $this->handler);
    }
}
