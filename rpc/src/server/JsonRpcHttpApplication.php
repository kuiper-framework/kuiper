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

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 通用 JSON-RPC HTTP 应用.
 *
 * 健康检查请求返回 ok，其它 POST 请求交给 JSON-RPC handler。
 * 可用于 Slim、FrankenPHP、php-fpm 等任意 PSR-15 运行环境。
 */
final class JsonRpcHttpApplication implements RequestHandlerInterface
{
    // HEALTH_PATHS 完全包含 HEALTH_ONLY_PATHS，用展开显式表达包含关系
    private const HEALTH_PATHS = ['/', ...self::HEALTH_ONLY_PATHS];

    /**
     * 只允许 GET/HEAD 的健康检查路径（"/" 同时是 RPC 端点，POST 仍然可用）.
     */
    private const HEALTH_ONLY_PATHS = ['/status.html', '/health'];

    private const CONTENT_TYPE_TEXT = 'text/plain';

    /**
     * @param string[]|null $rpcPaths 允许 POST 的路径；null 表示允许任意 POST 路径（兼容旧客户端）
     */
    public function __construct(
        private readonly RequestHandlerInterface $rpcHandler,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly ?array $rpcPaths = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        $path = $request->getUri()->getPath();

        if (in_array($method, ['GET', 'HEAD'], true) && in_array($path, self::HEALTH_PATHS, true)) {
            return $this->textResponse(200, 'HEAD' === $method ? '' : 'ok');
        }

        if (in_array($path, self::HEALTH_ONLY_PATHS, true)) {
            return $this->textResponse(405, 'Method Not Allowed');
        }

        if ('POST' === $method) {
            if (null === $this->rpcPaths || in_array($path, $this->rpcPaths, true)) {
                return $this->rpcHandler->handle($request);
            }

            return $this->textResponse(404, 'Not Found');
        }

        return $this->textResponse(404, 'Not Found');
    }

    private function textResponse(int $statusCode, string $body): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($statusCode)
            ->withHeader('Content-Type', self::CONTENT_TYPE_TEXT);
        if ('' !== $body) {
            $response->getBody()->write($body);
        }

        return $response;
    }
}
