<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use kuiper\integration\web\fixtures\CreatesWebApp;
use kuiper\integration\web\fixtures\MiddlewareAuthenticationMiddleware;
use kuiper\integration\web\fixtures\MiddlewareCorsMiddleware;
use kuiper\integration\web\fixtures\MiddlewareLoggingMiddleware;
use kuiper\integration\web\fixtures\MiddlewareProbeController;
use PHPUnit\Framework\TestCase;

/**
 * PSR-15 中间件链：认证、CORS、日志与短路.
 */
class MiddlewareTest extends TestCase
{
    use CreatesWebApp;

    public function testAuthenticationMiddlewareShortCircuits(): void
    {
        $app = $this->createApp(MiddlewareProbeController::class);
        $app->add(new MiddlewareAuthenticationMiddleware());

        $response = $this->dispatch($app, 'GET', '/probe', [], ['Authorization' => 'Token abc']);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(['error' => 'Unauthorized'], $this->decode($response));
    }

    public function testAuthenticatedRequestReachesController(): void
    {
        $app = $this->createApp(MiddlewareProbeController::class);
        $app->add(new MiddlewareAuthenticationMiddleware());

        $response = $this->dispatch($app, 'GET', '/probe', [], ['Authorization' => 'Bearer valid-token']);

        $this->assertSame(200, $response->getStatusCode());
        $data = $this->decode($response);
        $this->assertSame(['id' => 1, 'name' => 'User'], $data['user'] ?? null);
    }

    public function testCorsHeadersAreAddedToResponse(): void
    {
        $app = $this->createApp(MiddlewareProbeController::class);
        $app->add(new MiddlewareCorsMiddleware());

        $response = $this->dispatch($app, 'GET', '/probe', [], ['Origin' => 'https://example.com']);

        $this->assertSame('https://example.com', $response->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertStringContainsString('GET', $response->getHeaderLine('Access-Control-Allow-Methods'));
    }

    public function testLoggingMiddlewareRunsBeforeController(): void
    {
        $logging = new MiddlewareLoggingMiddleware();
        $app = $this->createApp(MiddlewareProbeController::class);
        $app->add($logging);

        $this->dispatch($app, 'GET', '/probe');

        $requestLogs = array_filter($logging->getLogs(), static fn ($log) => 'request' === $log['type']);
        $this->assertNotEmpty($requestLogs, '中间件应在控制器执行前记录请求');
    }
}
