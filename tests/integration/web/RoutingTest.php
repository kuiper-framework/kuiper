<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use kuiper\integration\web\fixtures\CreatesWebApp;
use kuiper\integration\web\fixtures\NamedRouteController;
use PHPUnit\Framework\TestCase;

/**
 * 路由匹配语义：404、405、命名路由、多路径映射.
 */
class RoutingTest extends TestCase
{
    use CreatesWebApp;

    public function testUnknownPathReturns404(): void
    {
        $app = $this->createApp(NamedRouteController::class);

        $response = $this->dispatch($app, 'GET', '/no-such-path');

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testWrongVerbReturns405(): void
    {
        $app = $this->createApp(NamedRouteController::class);

        $response = $this->dispatch($app, 'POST', '/users');

        $this->assertSame(405, $response->getStatusCode());
    }

    public function testNamedRouteIsRegistered(): void
    {
        $app = $this->createApp(NamedRouteController::class);

        $route = $app->getRouteCollector()->getNamedRoute('users.index');

        $this->assertSame('/users', $route->getPattern());
        $this->assertSame('users.index', $route->getName());
    }

    public function testMultiplePatternsFromSingleAttribute(): void
    {
        $app = $this->createApp(NamedRouteController::class);

        foreach (['/legacy/users', '/v1/users'] as $path) {
            $response = $this->dispatch($app, 'GET', $path);
            $this->assertSame(200, $response->getStatusCode(), $path.' 应命中映射');
            $this->assertSame('legacy', (string) $response->getBody());
        }
    }
}
