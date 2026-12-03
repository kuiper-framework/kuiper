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
use kuiper\rpc\transporter\Endpoint;
use PHPUnit\Framework\TestCase;

/**
 * 客户端 NamespaceAsHost 中间件：endpoint 的 host 为空时用服务命名空间补齐.
 *
 * 这是 v0.8「零配置寻址」语义的运行时兜底：框架自建客户端的 host 已在装配层
 * （RpcClientConfiguration::createEndpoint）解析好，这里覆盖手工装配的场景。
 */
class NamespaceAsHostTest extends TestCase
{
    private function createRequest(?Endpoint $endpoint = null, string $namespace = 'winwin-event-bus'): RpcRequest
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', $namespace, '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'publish', []);

        return new RpcRequest($rpcMethod, [], $endpoint);
    }

    public function testFillsEmptyHostWithNamespace(): void
    {
        $handler = new RecordingHandler();

        (new NamespaceAsHost())->process($this->createRequest(new Endpoint('http', '', 8000, path: '/rpc')), $handler);

        $this->assertNotNull($handler->request);
        $endpoint = $handler->request->getEndpoint();
        $this->assertNotNull($endpoint);
        $this->assertSame('winwin-event-bus', $endpoint->getHost());
        $this->assertSame(8000, $endpoint->getPort());
        $this->assertSame('/rpc', $endpoint->getPath());
    }

    public function testKeepsConfiguredHost(): void
    {
        $handler = new RecordingHandler();

        (new NamespaceAsHost())->process($this->createRequest(new Endpoint('http', '10.0.0.1', 8080, path: '/rpc')), $handler);

        $this->assertNotNull($handler->request);
        $endpoint = $handler->request->getEndpoint();
        $this->assertNotNull($endpoint);
        $this->assertSame('10.0.0.1', $endpoint->getHost());
        $this->assertSame(8080, $endpoint->getPort());
    }

    public function testEmptyNamespaceLeavesHostUntouched(): void
    {
        $handler = new RecordingHandler();

        (new NamespaceAsHost())->process($this->createRequest(new Endpoint('http', '', 8000, path: '/rpc'), ''), $handler);

        $this->assertNotNull($handler->request);
        $endpoint = $handler->request->getEndpoint();
        $this->assertNotNull($endpoint);
        $this->assertSame('', $endpoint->getHost());
    }

    public function testRequestWithoutEndpointIsPassedThrough(): void
    {
        $handler = new RecordingHandler();

        (new NamespaceAsHost())->process($this->createRequest(), $handler);

        $this->assertNotNull($handler->request);
        $this->assertNull($handler->request->getEndpoint());
    }

    public function testConfiguredPortOverridesEndpointPort(): void
    {
        $handler = new RecordingHandler();

        (new NamespaceAsHost(9000))->process($this->createRequest(new Endpoint('http', '', 8000, path: '/rpc')), $handler);

        $this->assertNotNull($handler->request);
        $endpoint = $handler->request->getEndpoint();
        $this->assertNotNull($endpoint);
        $this->assertSame('winwin-event-bus', $endpoint->getHost());
        $this->assertSame(9000, $endpoint->getPort());
    }

    public function testSubDomainIsAppendedToNamespace(): void
    {
        $handler = new RecordingHandler();

        (new NamespaceAsHost(null, '.svc.cluster.local'))->process(
            $this->createRequest(new Endpoint('http', '', 8000, path: '/rpc')),
            $handler
        );

        $this->assertNotNull($handler->request);
        $endpoint = $handler->request->getEndpoint();
        $this->assertNotNull($endpoint);
        $this->assertSame('winwin-event-bus.svc.cluster.local', $endpoint->getHost());
    }

    public function testOriginalRequestIsNotModified(): void
    {
        $request = $this->createRequest(new Endpoint('http', '', 8000, path: '/rpc'));

        (new NamespaceAsHost())->process($request, new RecordingHandler());

        $endpoint = $request->getEndpoint();
        $this->assertNotNull($endpoint);
        $this->assertSame('', $endpoint->getHost());
    }
}
