<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use kuiper\integration\web\fixtures\CreatesWebApp;
use kuiper\integration\web\fixtures\HttpVerbsController;
use PHPUnit\Framework\TestCase;

/**
 * 路由属性全链路：#[GetMapping] 等属性经 AttributeProcessor 注册后，
 * 真实 Slim App 能按动词与路径正确分发.
 */
class IndexTest extends TestCase
{
    use CreatesWebApp;

    public function testAllHttpVerbsDispatchToController(): void
    {
        $app = $this->createApp(HttpVerbsController::class);

        $this->assertSame(['id' => '7'], $this->decode($this->dispatch($app, 'GET', '/api/items/7')));

        $response = $this->dispatch($app, 'POST', '/api/items', ['name' => 'demo']);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['created' => '{"name":"demo"}'], $this->decode($response));

        $this->assertSame(['updated' => '7'], $this->decode($this->dispatch($app, 'PUT', '/api/items/7')));
        $this->assertSame(['patched' => '7'], $this->decode($this->dispatch($app, 'PATCH', '/api/items/7')));
        $this->assertSame(['deleted' => '7'], $this->decode($this->dispatch($app, 'DELETE', '/api/items/7')));
    }

    public function testQueryParametersReachController(): void
    {
        $app = $this->createApp(HttpVerbsController::class);

        $response = $this->dispatch($app, 'GET', '/api/items?page=2&size=10');

        $this->assertSame(['query' => ['page' => '2', 'size' => '10']], $this->decode($response));
    }

    public function testClassLevelPrefixIsApplied(): void
    {
        $app = $this->createApp(HttpVerbsController::class);
        $patterns = array_map(
            static fn ($route) => $route->getPattern(),
            $app->getRouteCollector()->getRoutes()
        );

        $this->assertContains('/api/items/{id}', $patterns);
        $this->assertContains('/api/items', $patterns);
    }
}
