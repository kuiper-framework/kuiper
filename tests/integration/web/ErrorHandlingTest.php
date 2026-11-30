<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use kuiper\integration\web\fixtures\CreatesWebApp;
use kuiper\integration\web\fixtures\FailingController;
use kuiper\integration\web\fixtures\StatusProbeController;
use PHPUnit\Framework\TestCase;

/**
 * 错误处理：控制器抛异常由 ErrorMiddleware 接管，返回对应状态码.
 */
class ErrorHandlingTest extends TestCase
{
    use CreatesWebApp;

    public function testControllerFailureBecomes500(): void
    {
        $app = $this->createApp(FailingController::class);

        $response = $this->dispatch($app, 'GET', '/failing/runtime');

        $this->assertSame(500, $response->getStatusCode());
    }

    public function testNotFoundStillReturns404(): void
    {
        $app = $this->createApp(FailingController::class);

        $response = $this->dispatch($app, 'GET', '/failing/no-such-route');

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testHealthyRouteStillSucceedsAfterErrors(): void
    {
        $app = $this->createApp(FailingController::class, StatusProbeController::class);

        $this->assertSame(500, $this->dispatch($app, 'GET', '/failing/runtime')->getStatusCode());

        // 出错之后其他路由继续正常工作
        $response = $this->dispatch($app, 'GET', '/probe/status');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($this->decode($response)['ok'] ?? false);
    }
}
