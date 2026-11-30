<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\message;

use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use PHPUnit\Framework\TestCase;

class RpcResponseTest extends TestCase
{
    private RpcRequest $request;

    protected function setUp(): void
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod(
            'UserService',
            $serviceLocator,
            'getUser',
            ['id' => 1]
        );
        $this->request = new RpcRequest($rpcMethod);
    }

    public function testWithResultReturnsNewInstance(): void
    {
        $response = new RpcResponse($this->request, ['name' => 'test']);
        $newResponse = $response->withResult(['name' => 'updated']);

        $this->assertNotSame($response, $newResponse);
        $this->assertEquals(['name' => 'test'], $response->getResult());
        $this->assertEquals(['name' => 'updated'], $newResponse->getResult());
        $this->assertSame($this->request, $newResponse->getRequest());
    }

    public function testWithErrorReturnsNewInstance(): void
    {
        $response = new RpcResponse($this->request, ['name' => 'test']);
        $error = new \RuntimeException('error');
        $newResponse = $response->withError($error);

        $this->assertNotSame($response, $newResponse);
        $this->assertNull($response->getError());
        $this->assertSame($error, $newResponse->getError());
        $this->assertSame($this->request, $newResponse->getRequest());
    }

    public function testGetResultWhenNoError(): void
    {
        $response = new RpcResponse($this->request, ['name' => 'test']);
        $this->assertEquals(['name' => 'test'], $response->getResult());
        $this->assertNull($response->getError());
    }
}
