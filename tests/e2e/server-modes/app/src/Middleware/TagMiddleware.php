<?php

declare(strict_types=1);

namespace KuiperE2e\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 端到端矩阵的中间件 fixture.
 *
 * 只对 /api/admin 前缀的请求生效：给响应加 X-E2E-Tag 头。
 * 矩阵用它验证「走中间件的路由」在三种服务器形态下行为一致，
 * 同时验证未命中中间件的 /api/echo 不带该头（区分度）。
 */
class TagMiddleware implements MiddlewareInterface
{
    public const HEADER = 'X-E2E-Tag';

    public const VALUE = 'tagged-by-middleware';

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        if (str_starts_with($request->getUri()->getPath(), '/api/admin')) {
            return $response->withHeader(self::HEADER, self::VALUE);
        }

        return $response;
    }
}
