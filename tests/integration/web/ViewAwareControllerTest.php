<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use kuiper\integration\web\fixtures\CreatesWebApp;
use kuiper\integration\web\fixtures\view\ViewAwareController;
use kuiper\web\view\PhpView;
use PHPUnit\Framework\TestCase;

/**
 * ViewAware 控制器：ControllerTrait::render() 在真实请求中产出渲染后的响应.
 */
class ViewAwareControllerTest extends TestCase
{
    use CreatesWebApp;

    public function testControllerRendersView(): void
    {
        $controller = new ViewAwareController();
        $controller->setView(new PhpView(__DIR__.'/fixtures/view/templates'));
        $this->controllerInstances[ViewAwareController::class] = $controller;

        $app = $this->createApp(ViewAwareController::class);

        $response = $this->dispatch($app, 'GET', '/view-aware');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('<h1>Hello, World!</h1>', trim((string) $response->getBody()));
    }
}
