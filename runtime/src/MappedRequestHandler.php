<?php

declare(strict_types=1);

namespace kuiper\runtime;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 按请求特征把请求分发给不同的 PSR-15 handler.
 *
 * 用于在同一个进程里同时提供 web 页面和 JSON-RPC 服务：
 *
 * ```php
 * new MappedRequestHandler($webHandler, [
 *     [MappedRequestHandler::byPathPrefix('/rpc'), $rpcHandler],
 *     [MappedRequestHandler::byPort(8081), $rpcHandler],
 * ]);
 * ```
 */
final class MappedRequestHandler implements RequestHandlerInterface
{
    /**
     * @param list<array{0: callable(ServerRequestInterface): bool, 1: RequestHandlerInterface}> $routes
     */
    public function __construct(
        private readonly RequestHandlerInterface $fallback,
        private readonly array $routes = [],
    ) {
    }

    /**
     * 匹配路径前缀（`/rpc` 也匹配 `/rpc/`，但不匹配 `/rpcs`）.
     *
     * @return callable(ServerRequestInterface): bool
     */
    public static function byPathPrefix(string $prefix): callable
    {
        $prefix = '/'.trim($prefix, '/');
        if ('/' === $prefix) {
            // 空前缀等价于匹配所有请求，避免误以为只能匹配根路径
            return static fn (ServerRequestInterface $request): bool => true;
        }

        return static function (ServerRequestInterface $request) use ($prefix): bool {
            $path = $request->getUri()->getPath();

            return $path === $prefix || str_starts_with($path, $prefix.'/');
        };
    }

    /**
     * 匹配请求端口.
     *
     * URI 未显式带端口时（http 80 / https 443）回退到 SERVER_PORT.
     *
     * @return callable(ServerRequestInterface): bool
     */
    public static function byPort(int $port): callable
    {
        return static function (ServerRequestInterface $request) use ($port): bool {
            $actual = $request->getUri()->getPort();
            if (null === $actual) {
                $actual = (int) ($request->getServerParams()['SERVER_PORT'] ?? 0);
            }

            return (int) $actual === $port;
        };
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        foreach ($this->routes as [$matcher, $handler]) {
            if ($matcher($request)) {
                return $handler->handle($request);
            }
        }

        return $this->fallback->handle($request);
    }
}
