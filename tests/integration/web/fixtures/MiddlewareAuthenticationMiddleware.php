<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * 文档示例 AuthenticationMiddleware 类 - 用于测试
 */
class MiddlewareAuthenticationMiddleware implements MiddlewareInterface
{
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $token = $request->getHeaderLine('Authorization');

        if (!$this->isValidToken($token)) {
            $response = new Response();
            $response->getBody()->write(json_encode(['error' => 'Unauthorized']));

            return $response
                ->withStatus(401)
                ->withHeader('Content-Type', 'application/json');
        }

        // 将用户信息添加到请求中
        $user = $this->getUserFromToken($token);
        $request = $request->withAttribute('user', $user);

        return $handler->handle($request);
    }

    private function isValidToken(string $token): bool
    {
        return str_starts_with($token, 'Bearer ');
    }

    private function getUserFromToken(string $token): array
    {
        // 解析 token 获取用户信息
        return ['id' => 1, 'name' => 'User'];
    }
}
