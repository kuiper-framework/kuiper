<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\message;

use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\ServiceLocatorImpl;
use PHPUnit\Framework\TestCase;

class RpcMethodTest extends TestCase
{
    private ServiceLocatorImpl $serviceLocator;

    protected function setUp(): void
    {
        $this->serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
    }

    public function testWithArgumentsReturnsNewInstance(): void
    {
        $method = new RpcMethod(
            'UserService',
            $this->serviceLocator,
            'getUser',
            ['id' => 1]
        );
        $newMethod = $method->withArguments(['id' => 2]);

        $this->assertNotSame($method, $newMethod);
        $this->assertEquals(['id' => 1], $method->getArguments());
        $this->assertEquals(['id' => 2], $newMethod->getArguments());
    }

    public function testWithResultReturnsNewInstance(): void
    {
        $method = new RpcMethod(
            'UserService',
            $this->serviceLocator,
            'getUser',
            ['id' => 1]
        );
        $newMethod = $method->withResult(['name' => 'test']);

        $this->assertNotSame($method, $newMethod);
        $this->assertEquals([], $method->getResult());
        $this->assertEquals(['name' => 'test'], $newMethod->getResult());
    }

    public function testGetTargetClassWithString(): void
    {
        $method = new RpcMethod(
            'UserService',
            $this->serviceLocator,
            'getUser',
            []
        );

        $this->assertEquals('UserService', $method->getTargetClass());
    }

    public function testGetTargetClassWithObject(): void
    {
        $service = new class {
            public function getUser(): void
            {
            }
        };
        $method = new RpcMethod(
            $service,
            $this->serviceLocator,
            'getUser',
            []
        );

        $this->assertEquals(get_class($service), $method->getTargetClass());
    }
}
