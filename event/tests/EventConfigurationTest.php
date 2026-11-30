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
use kuiper\event\EventListenerInterface;
use kuiper\event\EventRegistryInterface;
use kuiper\event\fixtures\HelloEvent;
use kuiper\event\fixtures\OtherEvent;
use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * EventConfiguration 负责把容器里的监听器接到事件分发器上.
 *
 * 三条注册路径：
 *  1. #[EventListener] 组件（组件扫描发现）；
 *  2. application.listeners 配置；
 *  3. application.bootstrap_listeners 配置。
 */
class EventConfigurationTest extends TestCase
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

    public function testGetDefinitionsFailsWithoutContainerBuilder(): void
    {
        $configuration = new EventConfiguration();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('ContainerBuilder is not injected');

        $configuration->getDefinitions();
    }

    public function testEventListenerAttributeComponentIsDiscoveredAndRegistered(): void
    {
        $container = $this->buildContainer();
        $dispatcher = $container->get(EventDispatcherInterface::class);

        $event = new HelloEvent();
        $dispatcher->dispatch($event);

        $this->assertTrue($event->byAttribute, '#[EventListener(HelloEvent::class)] 组件应被注册并调用');
    }

    public function testListenerInterfaceComponentUsesItsSubscribedEvent(): void
    {
        $container = $this->buildContainer();
        $dispatcher = $container->get(EventDispatcherInterface::class);

        $event = new HelloEvent();
        $dispatcher->dispatch($event);

        $this->assertTrue($event->byListenerInterface, 'EventListenerInterface 应按 getSubscribedEvent() 注册');
    }

    public function testSubscriberComponentIsRegisteredForEverySubscribedEvent(): void
    {
        $container = $this->buildContainer();
        $dispatcher = $container->get(EventDispatcherInterface::class);

        $hello = new HelloEvent();
        $dispatcher->dispatch($hello);
        $other = new OtherEvent();
        $dispatcher->dispatch($other);

        $this->assertTrue($hello->bySubscriber);
        $this->assertTrue($other->bySubscriber);
    }

    public function testListenerOfAnotherEventIsNotCalled(): void
    {
        $container = $this->buildContainer();
        $dispatcher = $container->get(EventDispatcherInterface::class);

        $other = new OtherEvent();
        $dispatcher->dispatch($other);

        // 只监听 HelloEvent 的两个监听器不应被触发
        $this->assertFalse($other->byAttribute);
        $this->assertFalse($other->byListenerInterface);
    }

    public function testEventRegistryIsBoundToTheEventDispatcher(): void
    {
        $container = $this->buildContainer();

        $this->assertInstanceOf(EventDispatcher::class, $container->get(EventRegistryInterface::class));
    }

    public function testListenersAreRegisteredLazilyOnFirstDispatch(): void
    {
        $container = $this->buildContainer();
        $registry = $container->get(EventRegistryInterface::class);
        $dispatcher = $container->get(EventDispatcherInterface::class);

        // 第一次 dispatch 之前还没有注册任何监听器
        $this->assertFalse($registry->getDelegateEventDispatcher()->hasListeners(HelloEvent::class));

        $dispatcher->dispatch(new HelloEvent());

        $this->assertTrue($registry->getDelegateEventDispatcher()->hasListeners(HelloEvent::class));
    }

    public function testListenersFromApplicationListenersConfigAreRegistered(): void
    {
        $container = $this->buildContainer([
            'application' => [
                'listeners' => [ConfigListener::class],
            ],
        ]);
        $dispatcher = $container->get(EventDispatcherInterface::class);

        $event = new ConfigEvent();
        $dispatcher->dispatch($event);

        $this->assertTrue($event->handled);
    }

    public function testListenersFromApplicationBootstrapListenersConfigAreRegistered(): void
    {
        $container = $this->buildContainer([
            'application' => [
                'bootstrap_listeners' => [ConfigListener::class],
            ],
        ]);
        $dispatcher = $container->get(EventDispatcherInterface::class);

        $event = new ConfigEvent();
        $dispatcher->dispatch($event);

        $this->assertTrue($event->handled);
    }

    public function testListenerRegisteredWithACustomEventNameIsNeverDispatched(): void
    {
        // EventDispatcher::dispatch() 用事件的**精确类名**作为事件名，不接受自定义事件名，
        // 所以 application.listeners 用 map 形式配的自定义事件名虽然注册成功，但永远不会被触发
        $container = $this->buildContainer([
            'application' => [
                'listeners' => ['custom.event' => CallableListener::class],
            ],
        ]);
        $dispatcher = $container->get(EventDispatcherInterface::class);
        $registry = $container->get(EventRegistryInterface::class);

        $event = new ConfigEvent();
        $dispatcher->dispatch($event);

        // 监听器确实注册在 'custom.event' 上
        $this->assertNotEmpty($registry->getDelegateEventDispatcher()->getListeners('custom.event'));
        // 但 dispatch() 用类名匹配，触发不到
        $this->assertFalse($event->handled);
    }

    public function testListenerMatchingNoRegistrationRuleIsSilentlyIgnored(): void
    {
        // 既没有实现 EventListenerInterface/EventSubscriberInterface，也不可调用：
        // 当前实现三个分支都不命中时静默丢弃，不注册也不报错
        $container = $this->buildContainer([
            'application' => [
                'listeners' => [NotAListener::class],
            ],
        ]);
        $dispatcher = $container->get(EventDispatcherInterface::class);

        $event = new ConfigEvent();
        $dispatcher->dispatch($event);

        $this->assertFalse($event->handled);
    }

    private function buildContainer(array $config = []): ContainerInterface
    {
        $classLoader = require dirname(__DIR__, 2).'/vendor/autoload.php';
        $builder = new ContainerBuilder($classLoader, Config::create($config));
        $builder->addConfiguration(new EventConfiguration());
        $builder->componentScan(['kuiper\event\fixtures']);

        return $builder->build();
    }
}

/**
 * 通过 application.listeners / application.bootstrap_listeners 注册的监听器.
 *
 * 放在测试文件里，避免被组件扫描重复注册.
 */
class ConfigListener implements EventListenerInterface
{
    public function __invoke(object $event): void
    {
        if ($event instanceof ConfigEvent) {
            $event->handled = true;
        }
    }

    public function getSubscribedEvent(): string
    {
        return ConfigEvent::class;
    }
}

class NotAListener
{
}

/**
 * 可调用但没有实现 EventListenerInterface 的监听器.
 *
 * 走 EventConfiguration 的 "is_callable" 分支，事件名取配置里的键.
 */
class CallableListener
{
    public function __invoke(object $event): void
    {
        if ($event instanceof ConfigEvent) {
            $event->handled = true;
        }
    }
}

class ConfigEvent
{
    public bool $handled = false;
}
