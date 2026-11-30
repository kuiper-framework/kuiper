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

namespace kuiper\rpc\message;

use kuiper\rpc\transporter\Endpoint;
use PHPUnit\Framework\TestCase;

class RpcRequestTest extends TestCase
{
    private ServiceLocatorInterface $serviceLocator;
    private RpcMethodInterface $rpcMethod;

    protected function setUp(): void
    {
        $this->serviceLocator = new ServiceLocatorImpl('service', 'ns', '1.0');
        $this->rpcMethod = new RpcMethod('MyClass', $this->serviceLocator, 'myMethod', ['arg1']);
    }

    public function testWithRpcMethodReturnsNewInstance(): void
    {
        $request = new RpcRequest($this->rpcMethod);
        $newMethod = new RpcMethod('OtherClass', $this->serviceLocator, 'otherMethod', []);
        $newRequest = $request->withRpcMethod($newMethod);

        $this->assertNotSame($request, $newRequest);
        $this->assertSame($this->rpcMethod, $request->getRpcMethod());
        $this->assertSame($newMethod, $newRequest->getRpcMethod());
    }

    public function testWithEndpointReturnsNewInstance(): void
    {
        $request = new RpcRequest($this->rpcMethod);
        $endpoint = Endpoint::fromAddress('127.0.0.1:8080');
        $newRequest = $request->withEndpoint($endpoint);

        $this->assertNotSame($request, $newRequest);
        $this->assertNull($request->getEndpoint());
        $this->assertSame($endpoint, $newRequest->getEndpoint());
    }

    public function testWithAttributeAccumulatesAttributes(): void
    {
        $request = new RpcRequest($this->rpcMethod);
        $request2 = $request->withAttribute('key1', 'value1');
        $request3 = $request2->withAttribute('key2', 'value2');

        $this->assertNotSame($request, $request2);
        $this->assertEmpty($request->getAttributes());
        $this->assertEquals(['key1' => 'value1'], $request2->getAttributes());
        $this->assertEquals(['key1' => 'value1', 'key2' => 'value2'], $request3->getAttributes());
    }

    public function testGetAttributeWithDefault(): void
    {
        $request = new RpcRequest($this->rpcMethod);

        $this->assertNull($request->getAttribute('nonexistent'));
        $this->assertEquals('default', $request->getAttribute('nonexistent', 'default'));
    }
}
