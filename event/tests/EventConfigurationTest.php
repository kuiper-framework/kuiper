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
use Psr\Log\LoggerInterface;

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

        // 历史遗留配置项仍然可用，但已标记废弃
        $this->expectUserDeprecationMessageMatches('/application\.bootstrap_listeners is deprecated/');

        $event = new ConfigEvent();
        $dispatcher->dispatch($event);

        $this->assertTrue($event->handled);
    }

    public function testBootstrapListenersConfigIsDeprecated(): void
    {
        // application.bootstrap_listeners 与 application.listeners 语义完全相同，
        // 前者是历史遗留别名，保留兼容但标记废弃
        $container = $this->buildContainer([
            'application' => [
                'bootstrap_listeners' => [ConfigListener::class],
            ],
        ]);
        $dispatcher = $container->get(EventDispatcherInterface::class);

        $this->expectUserDeprecationMessageMatches('/application\.bootstrap_listeners is deprecated/');

        $dispatcher->dispatch(new ConfigEvent());
    }

    public function testListenerRegisteredWithACustomEventNameIsDispatchedByThatName(): void
    {
        // application.listeners 用 map 形式配的自定义事件名，
        // dispatch() 显式带上事件名时就能触发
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
        // 按类名分发时不会触发
        $this->assertFalse($event->handled);

        $dispatcher->dispatch($event, 'custom.event');

        $this->assertTrue($event->handled);
    }

    public function testListenerRegisteredWithACustomEventNameOverridesItsOwnSubscribedEvent(): void
    {
        // 配置里显式给出的事件名优先于监听器自己声明的事件名
        $container = $this->buildContainer([
            'application' => [
                'listeners' => ['custom.event' => ConfigListener::class],
            ],
        ]);
        $dispatcher = $container->get(EventDispatcherInterface::class);
        $registry = $container->get(EventRegistryInterface::class);

        $event = new ConfigEvent();
        $dispatcher->dispatch($event, 'custom.event');

        $this->assertTrue($event->handled);
        // 监听器注册在配置给出的事件名上，而不是它自己声明的事件名上
        $this->assertNotEmpty($registry->getDelegateEventDispatcher()->getListeners('custom.event'));
        $this->assertEmpty($registry->getDelegateEventDispatcher()->getListeners(ConfigEvent::class));
    }

    public function testListenerMatchingNoRegistrationRuleIsReportedAndIgnored(): void
    {
        // 既没有实现 EventListenerInterface/EventSubscriberInterface，也不可调用：
        // 三个注册分支都不命中时要留下日志，不能静默丢弃
        $logger = new EventConfigurationTestLogger();
        $container = $this->buildContainer([
            'application' => [
                'listeners' => [NotAListener::class],
            ],
        ], $logger);
        $dispatcher = $container->get(EventDispatcherInterface::class);

        $event = new ConfigEvent();
        $dispatcher->dispatch($event);

        $this->assertFalse($event->handled);
        $this->assertNotEmpty($logger->warnings);
        $this->assertStringContainsString(NotAListener::class, $logger->warnings[0]);
    }

    private function buildContainer(array $config = [], ?LoggerInterface $logger = null): ContainerInterface
    {
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, Config::create($config));
        $builder->addConfiguration(new EventConfiguration());
        $builder->componentScan(['kuiper\event\fixtures']);
        if (null !== $logger) {
            $builder->addDefinitions([
                LoggerInterface::class => \DI\factory(static fn (): LoggerInterface => $logger),
            ]);
        }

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

/**
 * 收集日志，用于断言被丢弃的监听器有被记录下来.
 */
class EventConfigurationTestLogger implements LoggerInterface
{
    /**
     * @var string[]
     */
    public array $warnings = [];

    public function emergency(string|\Stringable $message, array $context = []): void
    {
    }

    public function alert(string|\Stringable $message, array $context = []): void
    {
    }

    public function critical(string|\Stringable $message, array $context = []): void
    {
    }

    public function error(string|\Stringable $message, array $context = []): void
    {
    }

    public function warning(string|\Stringable $message, array $context = []): void
    {
        $this->warnings[] = (string) $message;
    }

    public function notice(string|\Stringable $message, array $context = []): void
    {
    }

    public function info(string|\Stringable $message, array $context = []): void
    {
    }

    public function debug(string|\Stringable $message, array $context = []): void
    {
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
    }
}
