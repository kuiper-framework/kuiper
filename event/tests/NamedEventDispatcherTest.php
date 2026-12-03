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

use kuiper\di\ComponentCollection;
use kuiper\di\ContainerBuilder;
use kuiper\event\EventConfiguration;
use kuiper\event\EventDispatcher;
use kuiper\event\EventRegistryInterface;
use kuiper\event\LazyEventDispatcher;
use kuiper\event\NamedEventDispatcherInterface;
use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * NamedEventDispatcherInterface：自定义事件名的类型安全入口.
 *
 * PSR-14 的 dispatch(object $event) 没有事件名参数，且不能修改（BC 红线）；
 * kuiper 提供可选的能力接口让调用方在静态类型上安全地按事件名分发.
 */
class NamedEventDispatcherTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ComponentCollection::clearInstance();
    }

    protected function tearDown(): void
    {
        ComponentCollection::clearInstance();
        parent::tearDown();
    }

    public function testPsr14InterfaceRemainsUnchanged(): void
    {
        // 红线：PSR-14 接口不能被加上事件名参数（第三方实现者依赖它）
        $this->assertSame(['dispatch'], get_class_methods(EventDispatcherInterface::class));
        $method = new \ReflectionMethod(EventDispatcherInterface::class, 'dispatch');
        $this->assertSame(1, $method->getNumberOfParameters());
    }

    public function testEventDispatcherImplementsTheNamedInterface(): void
    {
        $this->assertInstanceOf(NamedEventDispatcherInterface::class, new EventDispatcher());
    }

    public function testDispatchNamedCallsTheListenerOfThatName(): void
    {
        $dispatcher = new EventDispatcher();
        $called = 0;
        $dispatcher->addListener('custom.event', static function () use (&$called): void {
            ++$called;
        });

        $dispatcher->dispatchNamed(new DispatcherEvent(), 'custom.event');

        $this->assertSame(1, $called);
    }

    public function testDispatchNamedDoesNotBreakClassNameMatching(): void
    {
        // 按事件类名精确匹配的语义保持不变：事件名只影响本次分发
        $dispatcher = new EventDispatcher();
        $called = [];
        $dispatcher->addListener(DispatcherEvent::class, static function () use (&$called): void {
            $called[] = 'class';
        });
        $dispatcher->addListener('custom.event', static function () use (&$called): void {
            $called[] = 'custom';
        });

        $dispatcher->dispatchNamed(new DispatcherEvent(), 'custom.event');
        $this->assertSame(['custom'], $called);

        $dispatcher->dispatch(new DispatcherEvent());
        $this->assertSame(['custom', 'class'], $called);
    }

    public function testDispatchNamedWithAnEmptyNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new EventDispatcher())->dispatchNamed(new DispatcherEvent(), '');
    }

    public function testLazyEventDispatcherDelegatesNamedDispatch(): void
    {
        $delegate = new EventDispatcher();
        $called = 0;
        $delegate->addListener('custom.event', static function () use (&$called): void {
            ++$called;
        });
        $dispatcher = new LazyEventDispatcher($delegate, static function (): void {
        });

        $this->assertInstanceOf(NamedEventDispatcherInterface::class, $dispatcher);
        $dispatcher->dispatchNamed(new DispatcherEvent(), 'custom.event');

        $this->assertSame(1, $called);
    }

    public function testLazyEventDispatcherInitializesListenersBeforeNamedDispatch(): void
    {
        $delegate = new EventDispatcher();
        $initialized = false;
        $dispatcher = new LazyEventDispatcher($delegate, static function () use ($delegate, &$initialized): void {
            $initialized = true;
            // 监听器在首次分发时才注册
            $delegate->addListener('custom.event', static function (): void {
            });
        });

        $dispatcher->dispatchNamed(new DispatcherEvent(), 'custom.event');

        $this->assertTrue($initialized);
    }

    public function testContainerResolvesTheNamedInterfaceToTheSameDispatcher(): void
    {
        $container = $this->buildContainer();

        $psr = $container->get(EventDispatcherInterface::class);
        $named = $container->get(NamedEventDispatcherInterface::class);

        // 同一个实例：监听器注册与分发不会因为接口不同而分裂
        $this->assertSame($psr, $named);
        $this->assertInstanceOf(LazyEventDispatcher::class, $named);
    }

    public function testContainerResolvedDispatcherDispatchesByCustomName(): void
    {
        $container = $this->buildContainer([
            'application' => [
                'listeners' => ['custom.event' => CallableListener::class],
            ],
        ]);
        $dispatcher = $container->get(NamedEventDispatcherInterface::class);
        $registry = $container->get(EventRegistryInterface::class);

        $event = new ConfigEvent();
        $dispatcher->dispatchNamed($event, 'custom.event');

        $this->assertTrue($event->handled);
        $this->assertNotEmpty($registry->getDelegateEventDispatcher()->getListeners('custom.event'));
    }

    public function testNamedInterfaceCanBeAutowiredIntoServices(): void
    {
        // 需要自定义事件名的服务直接按接口注入，在静态类型上就能调用 dispatchNamed
        $container = $this->buildContainer([
            'application' => [
                'listeners' => ['custom.event' => CallableListener::class],
            ],
        ]);

        $service = $container->get(NamedDispatchConsumer::class);

        $event = new ConfigEvent();
        $service->publish($event, 'custom.event');

        $this->assertTrue($event->handled);
    }

    private function buildContainer(array $config = []): ContainerInterface
    {
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, Config::create($config));
        $builder->addConfiguration(new EventConfiguration());
        $builder->componentScan(['kuiper\event\fixtures']);
        $builder->addDefinitions([
            NamedDispatchConsumer::class => \DI\autowire(NamedDispatchConsumer::class),
        ]);

        return $builder->build();
    }
}

/**
 * 按具体类型注入分发器的服务示例：只在静态类型上使用 dispatchNamed.
 */
class NamedDispatchConsumer
{
    public function __construct(private readonly NamedEventDispatcherInterface $dispatcher)
    {
    }

    public function publish(object $event, string $eventName): object
    {
        return $this->dispatcher->dispatchNamed($event, $eventName);
    }
}
