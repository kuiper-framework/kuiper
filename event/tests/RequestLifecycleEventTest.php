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

namespace kuiper\event\tests;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use kuiper\event\TelemetryFlushable;
use kuiper\runtime\event\RequestFinished;
use kuiper\runtime\event\RequestStarted;
use PHPUnit\Framework\TestCase;

/**
 * 请求生命周期事件对象（由 runtime 包提供，属于事件体系的一部分）.
 */
class RequestLifecycleEventTest extends TestCase
{
    public function testRequestStartedExposesRequestAndRuntime(): void
    {
        $request = new ServerRequest('GET', 'http://localhost/hello');
        $event = new RequestStarted($request, 'php');

        $this->assertSame($request, $event->getRequest());
        $this->assertSame('php', $event->getRuntime());
    }

    public function testRequestStartedKeepsTheGivenRuntimeMode(): void
    {
        foreach (['php', 'swoole', 'frankenphp'] as $mode) {
            $event = new RequestStarted(new ServerRequest('GET', 'http://localhost/'), $mode);

            $this->assertSame($mode, $event->getRuntime());
        }
    }

    public function testRequestFinishedOnSuccess(): void
    {
        $request = new ServerRequest('GET', 'http://localhost/hello');
        $response = new Response(204);
        $event = new RequestFinished($request, $response, null, 0.25, 'php');

        $this->assertSame($request, $event->getRequest());
        $this->assertSame($response, $event->getResponse());
        $this->assertNull($event->getException());
        $this->assertSame(0.25, $event->getDuration());
        $this->assertSame('php', $event->getRuntime());
        $this->assertFalse($event->isFailed());
    }

    public function testRequestFinishedOnFailure(): void
    {
        $request = new ServerRequest('GET', 'http://localhost/hello');
        $exception = new \RuntimeException('boom');
        $event = new RequestFinished($request, null, $exception, 1.5, 'swoole');

        $this->assertNull($event->getResponse());
        $this->assertSame($exception, $event->getException());
        $this->assertSame(1.5, $event->getDuration());
        $this->assertSame('swoole', $event->getRuntime());
        $this->assertTrue($event->isFailed());
    }

    public function testRequestFinishedIsTelemetryFlushable(): void
    {
        $event = new RequestFinished(
            new ServerRequest('GET', 'http://localhost/'),
            new Response(200),
            null,
            0.0,
            'php'
        );

        $this->assertInstanceOf(TelemetryFlushable::class, $event);
    }
}
