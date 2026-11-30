<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use kuiper\integration\web\fixtures\ControllerBehaviorController;
use kuiper\integration\web\fixtures\CreatesWebApp;
use PHPUnit\Framework\TestCase;

/**
 * 控制器生命周期：initialize() 提前返回、动作返回 null、request 可见性.
 */
class ControllerTest extends TestCase
{
    use CreatesWebApp;

    public function testInitializeCanShortCircuitAction(): void
    {
        $app = $this->createApp(ControllerBehaviorController::class);

        $response = $this->dispatch($app, 'GET', '/behavior/short-circuit', [], ['X-Blocked' => '1']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('blocked', (string) $response->getBody());
    }

    public function testActionRunsWhenInitializeReturnsNull(): void
    {
        $app = $this->createApp(ControllerBehaviorController::class);

        $response = $this->dispatch($app, 'GET', '/behavior/short-circuit');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('should-not-run', (string) $response->getBody());
    }

    public function testNullReturnFallsBackToControllerResponse(): void
    {
        $app = $this->createApp(ControllerBehaviorController::class);

        $response = $this->dispatch($app, 'GET', '/behavior/null-return');

        $this->assertSame('from-response', (string) $response->getBody());
    }

    public function testRequestIsInjectedIntoController(): void
    {
        $app = $this->createApp(ControllerBehaviorController::class);

        $response = $this->dispatch($app, 'GET', '/behavior/request-visible');

        $this->assertSame('uri:/behavior/request-visible', (string) $response->getBody());
    }
}
