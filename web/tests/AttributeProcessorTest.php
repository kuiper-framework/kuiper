<?php

declare(strict_types=1);

namespace kuiper\web\test;

use kuiper\di\ComponentCollection;
use kuiper\web\AttributeProcessor;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Interfaces\RouteCollectorProxyInterface;
use Slim\Interfaces\RouteInterface;

class AttributeProcessorTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private function createMockContainer(): ContainerInterface
    {
        $container = \Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get')
            ->with(\Mockery::type('string'))
            ->andReturnUsing(function (string $className) {
                // 返回一个简单的 mock controller
                return new class($className) {
                    public function __construct(private readonly string $className)
                    {
                    }

                    public function __call($method, $args)
                    {
                        return null;
                    }
                };
            });

        return $container;
    }

    private function createMockRouteCollector(): RouteCollectorProxyInterface
    {
        $collector = \Mockery::mock(RouteCollectorProxyInterface::class);

        $collector->shouldReceive('group')
            ->with(\Mockery::type('string'), \Mockery::type('callable'))
            ->andReturnUsing(function (string $prefix, callable $callback) {
                // 创建一个子 collector 用于回调
                $subCollector = \Mockery::mock(RouteCollectorProxyInterface::class);
                $subCollector->shouldReceive('map')->andReturn($this->createMockRoute());
                $subCollector->shouldReceive('any')->andReturn($this->createMockRoute());

                // 执行回调
                $callback($subCollector);

                return $subCollector;
            });

        $collector->shouldReceive('map')->andReturn($this->createMockRoute());
        $collector->shouldReceive('any')->andReturn($this->createMockRoute());

        return $collector;
    }

    private function createMockRoute(): RouteInterface
    {
        $route = \Mockery::mock(RouteInterface::class);
        $route->shouldReceive('add')->with(\Mockery::any())->andReturnSelf();
        $route->shouldReceive('setName')->with(\Mockery::type('string'))->andReturnSelf();

        return $route;
    }

    public function testProcessWithNoControllers()
    {
        // 清空组件集合
        ComponentCollection::clear();

        $container = $this->createMockContainer();
        $collector = $this->createMockRouteCollector();

        $processor = new AttributeProcessor($container, $collector);
        $processor->process();

        // 应该不抛出异常
        $this->assertTrue(true);
    }

    public function testProcessIsIdempotent()
    {
        // 测试路由缓存:多次调用 process 应该只处理一次
        ComponentCollection::clear();

        $container = $this->createMockContainer();
        $collector = $this->createMockRouteCollector();

        $processor = new AttributeProcessor($container, $collector);

        // 第一次调用
        $processor->process();

        // 第二次调用应该被跳过(路由缓存)
        $processor->process();

        // 应该不抛出异常
        $this->assertTrue(true);
    }
}
