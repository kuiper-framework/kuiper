<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * 文档示例 LoggingMiddleware 类 - 用于测试
 */
class MiddlewareLoggingMiddleware implements MiddlewareInterface
{
    private array $logs = [];

    public function __construct(
        private ?LoggerInterface $logger = null
    ) {}

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $startTime = microtime(true);

        // 记录请求
        $this->logs[] = [
            'type' => 'request',
            'method' => $request->getMethod(),
            'uri' => (string) $request->getUri(),
        ];

        // 继续处理请求
        $response = $handler->handle($request);

        // 记录响应
        $duration = microtime(true) - $startTime;
        $this->logs[] = [
            'type' => 'response',
            'status' => $response->getStatusCode(),
            'duration' => round($duration * 1000, 2) . 'ms',
        ];

        return $response;
    }

    public function getLogs(): array
    {
        return $this->logs;
    }

    public function clearLogs(): void
    {
        $this->logs = [];
    }
}
