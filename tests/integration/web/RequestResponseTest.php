<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use kuiper\integration\web\fixtures\CreatesWebApp;
use kuiper\integration\web\fixtures\StatusProbeController;
use PHPUnit\Framework\TestCase;

/**
 * 请求数据与响应状态/头部在真实请求链中正确传递.
 */
class RequestResponseTest extends TestCase
{
    use CreatesWebApp;

    public function testQueryAndHeadersVisibleInController(): void
    {
        $app = $this->createApp(StatusProbeController::class);

        $response = $this->dispatch($app, 'GET', '/probe/status?page=3', [], ['X-Trace-Id' => 'trace-123']);

        $data = $this->decode($response);
        $this->assertSame(['page' => '3'], $data['query']);
        $this->assertSame('trace-123', $data['header']);
    }

    public function testControllerControlsStatusAndHeaders(): void
    {
        $app = $this->createApp(StatusProbeController::class);

        $response = $this->dispatch($app, 'GET', '/probe/echo');

        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame('yes', $response->getHeaderLine('X-Echo'));
        $this->assertSame('echo', (string) $response->getBody());
    }

    public function testMultipleSequentialRequestsAreIndependent(): void
    {
        $app = $this->createApp(StatusProbeController::class);

        $first = $this->dispatch($app, 'GET', '/probe/status?page=1');
        $second = $this->dispatch($app, 'GET', '/probe/status?page=2');

        $this->assertSame(['page' => '1'], $this->decode($first)['query']);
        $this->assertSame(['page' => '2'], $this->decode($second)['query'], '控制器是 clone 的，请求之间不应串数据');
    }
}
