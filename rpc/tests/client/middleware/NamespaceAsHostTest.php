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

use kuiper\rpc\client\middleware\NamespaceAsHost;
use kuiper\rpc\client\middleware\fixtures\RecordingHandler;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\ServiceLocatorImpl;
use PHPUnit\Framework\TestCase;

/**
 * 客户端 NamespaceAsHost 中间件：把服务命名空间写入 rpc.host 请求属性.
 */
class NamespaceAsHostTest extends TestCase
{
    private function createRequest(array $attributes = []): RpcRequest
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'winwin-event-bus', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'publish', []);

        return new RpcRequest($rpcMethod, $attributes);
    }

    public function testSetsNamespaceAsHostAttribute(): void
    {
        $handler = new RecordingHandler();

        (new NamespaceAsHost())->process($this->createRequest(), $handler);

        $this->assertNotNull($handler->request);
        $this->assertSame('winwin-event-bus', $handler->request->getAttribute('rpc.host'));
    }

    public function testEmptyNamespaceSetsEmptyHostAttribute(): void
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', '', '1.0');
        $request = new RpcRequest(new RpcMethod('UserService', $serviceLocator, 'publish', []));

        $handler = new RecordingHandler();
        (new NamespaceAsHost())->process($request, $handler);

        $this->assertNotNull($handler->request);
        $this->assertSame('', $handler->request->getAttribute('rpc.host'));
    }

    public function testOriginalRequestIsNotModified(): void
    {
        $request = $this->createRequest();

        (new NamespaceAsHost())->process($request, new RecordingHandler());

        $this->assertNull($request->getAttribute('rpc.host'));
    }

    public function testOtherAttributesArePreserved(): void
    {
        $request = $this->createRequest(['rpc.span_id' => 'span-1']);

        $handler = new RecordingHandler();
        (new NamespaceAsHost())->process($request, $handler);

        $this->assertNotNull($handler->request);
        $this->assertSame('span-1', $handler->request->getAttribute('rpc.span_id'));
        $this->assertSame('winwin-event-bus', $handler->request->getAttribute('rpc.host'));
    }
}
