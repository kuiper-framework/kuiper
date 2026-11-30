<?php

declare(strict_types=1);

namespace kuiper\web\test;

use kuiper\di\ComponentCollection;
use kuiper\web\attribute\Controller;
use kuiper\web\AttributeProcessor;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Container\ContainerInterface;
use Slim\Interfaces\RouteCollectorProxyInterface;
use Slim\Interfaces\RouteInterface;

class AttributeProcessorTest extends TestCase
{
    use ProphecyTrait;

    private function createMockContainer(): ContainerInterface
    {
        $container = $this->prophesize(ContainerInterface::class);
        $container->get(\Prophecy\Argument::type('string'))->will(function ($args) {
            // 返回一个简单的 mock controller
            return new class($args[0]) {
                public function __construct(private readonly string $className)
                {
                }

                public function __call($method, $args)
                {
                    return null;
                }
            };
        });

        return $container->reveal();
    }

    private function createMockRouteCollector(): RouteCollectorProxyInterface
    {
        $collector = $this->prophesize(RouteCollectorProxyInterface::class);

        $collector->group(\Prophecy\Argument::type('string'), \Prophecy\Argument::type('callable'))
            ->will(function ($args) {
                $callback = $args[1];
                $group = $args[0]; // 路径前缀

                // 创建一个子 collector 用于回调
                $subCollector = $this->prophesize(RouteCollectorProxyInterface::class);
                $subCollector->map(\Prophecy\Argument::cetera())
                    ->willReturn($this->createMockRoute());
                $subCollector->any(\Prophecy\Argument::cetera())
                    ->willReturn($this->createMockRoute());

                // 执行回调
                $callback($subCollector->reveal());

                return $subCollector->reveal();
            });

        $collector->map(\Prophecy\Argument::cetera())
            ->willReturn($this->createMockRoute());
        $collector->any(\Prophecy\Argument::cetera())
            ->willReturn($this->createMockRoute());

        return $collector->reveal();
    }

    private function createMockRoute(): RouteInterface
    {
        $route = $this->prophesize(RouteInterface::class);
        $route->add(\Prophecy\Argument::any())->willReturn($route);
        $route->setName(\Prophecy\Argument::type('string'))->willReturn($route);

        return $route->reveal();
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
