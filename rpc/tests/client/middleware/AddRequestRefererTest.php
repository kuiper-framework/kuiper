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

namespace kuiper\rpc\tests\client\middleware;

use kuiper\rpc\client\middleware\AddRequestReferer;
use kuiper\rpc\client\middleware\fixtures\RecordingHandler;
use kuiper\rpc\message\RpcContext;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\ServiceLocatorImpl;
use PHPUnit\Framework\TestCase;

/**
 * 客户端 AddRequestReferer 中间件：补齐 trace_id / span_id.
 */
class AddRequestRefererTest extends TestCase
{
    private function createRequest(array $attributes = []): RpcRequest
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', []);

        return new RpcRequest($rpcMethod, $attributes);
    }

    public function testGeneratesTraceIdAndSpanIdWhenAbsent(): void
    {
        $handler = new RecordingHandler();

        (new AddRequestReferer())->process($this->createRequest(), $handler);

        $this->assertNotNull($handler->request);
        $traceId = $handler->request->getAttribute(RpcContext::TRACE_ID);
        $spanId = $handler->request->getAttribute(RpcContext::SPAN_ID);

        $this->assertIsString($traceId);
        $this->assertIsString($spanId);
        // trace id 为 16 字节、span id 为 8 字节的十六进制串
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $traceId);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $spanId);
    }

    public function testGeneratesDifferentTraceIdsForDifferentRequests(): void
    {
        $first = new RecordingHandler();
        $second = new RecordingHandler();
        $middleware = new AddRequestReferer();

        $middleware->process($this->createRequest(), $first);
        $middleware->process($this->createRequest(), $second);

        $this->assertNotNull($first->request);
        $this->assertNotNull($second->request);
        $this->assertNotSame(
            $first->request->getAttribute(RpcContext::TRACE_ID),
            $second->request->getAttribute(RpcContext::TRACE_ID)
        );
    }

    public function testKeepsExistingTraceIdAndSpanId(): void
    {
        $handler = new RecordingHandler();
        $request = $this->createRequest([
            RpcContext::TRACE_ID => 'existing-trace-id',
            RpcContext::SPAN_ID => 'existing-span-id',
        ]);

        (new AddRequestReferer())->process($request, $handler);

        $this->assertNotNull($handler->request);
        $this->assertSame('existing-trace-id', $handler->request->getAttribute(RpcContext::TRACE_ID));
        $this->assertSame('existing-span-id', $handler->request->getAttribute(RpcContext::SPAN_ID));
    }

    public function testGeneratesMissingSpanIdWhenOnlyTraceIdPresent(): void
    {
        $handler = new RecordingHandler();
        $request = $this->createRequest([RpcContext::TRACE_ID => 'existing-trace-id']);

        (new AddRequestReferer())->process($request, $handler);

        $this->assertNotNull($handler->request);
        $this->assertSame('existing-trace-id', $handler->request->getAttribute(RpcContext::TRACE_ID));
        $this->assertIsString($handler->request->getAttribute(RpcContext::SPAN_ID));
    }

    public function testOriginalRequestIsNotModified(): void
    {
        $request = $this->createRequest();

        (new AddRequestReferer())->process($request, new RecordingHandler());

        $this->assertNull($request->getAttribute(RpcContext::TRACE_ID));
        $this->assertNull($request->getAttribute(RpcContext::SPAN_ID));
    }
}
