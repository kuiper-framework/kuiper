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

use kuiper\event\EventDispatcher;
use kuiper\event\EventRegistryInterface;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventDispatcher as SymfonyEventDispatcher;

/**
 * EventDispatcher 是 Symfony EventDispatcher 的薄封装.
 *
 * 关键语义：事件名默认取事件的**精确类名**（Symfony 的 dispatch() 行为），
 * 不做父类/接口兜底 —— 监听父类事件的监听器收不到子类事件；
 * 也可以显式指定事件名，用于触发 application.listeners 里 map 形式配置的自定义事件名.
 */
class EventDispatcherTest extends TestCase
{
    public function testDispatchCallsListenerRegisteredForTheEventClass(): void
    {
        $dispatcher = new EventDispatcher();
        $called = 0;
        $dispatcher->addListener(DispatcherEvent::class, static function (object $event) use (&$called): void {
            ++$called;
        });

        $dispatcher->dispatch(new DispatcherEvent());

        $this->assertSame(1, $called);
    }

    public function testDispatchDoesNotCallListenerRegisteredForAnotherEvent(): void
    {
        $dispatcher = new EventDispatcher();
        $called = 0;
        $dispatcher->addListener(OtherDispatcherEvent::class, static function () use (&$called): void {
            ++$called;
        });

        $dispatcher->dispatch(new DispatcherEvent());

        $this->assertSame(0, $called);
    }

    public function testListenerIsNotCalledForSubclassEvent(): void
    {
        // 事件名按精确类名匹配：监听父类的监听器不会收到子类事件
        $dispatcher = new EventDispatcher();
        $called = 0;
        $dispatcher->addListener(ParentDispatcherEvent::class, static function () use (&$called): void {
            ++$called;
        });

        $dispatcher->dispatch(new ChildDispatcherEvent());
        $this->assertSame(0, $called);

        $dispatcher->dispatch(new ParentDispatcherEvent());
        $this->assertSame(1, $called);
    }

    public function testDispatchReturnsTheEventInstance(): void
    {
        $dispatcher = new EventDispatcher();
        $event = new DispatcherEvent();

        $this->assertSame($event, $dispatcher->dispatch($event));
    }

    public function testDispatchWithAnExplicitEventNameCallsTheListenerOfThatName(): void
    {
        // application.listeners 里 map 形式配置的自定义事件名要能真正被触发
        $dispatcher = new EventDispatcher();
        $called = 0;
        $dispatcher->addListener('custom.event', static function () use (&$called): void {
            ++$called;
        });

        $dispatcher->dispatch(new DispatcherEvent(), 'custom.event');

        $this->assertSame(1, $called);
    }

    public function testDispatchWithoutEventNameDoesNotCallTheListenerOfACustomName(): void
    {
        // 事件名仍然默认取精确类名，自定义事件名的监听器不会被类名匹配到
        $dispatcher = new EventDispatcher();
        $called = 0;
        $dispatcher->addListener('custom.event', static function () use (&$called): void {
            ++$called;
        });

        $dispatcher->dispatch(new DispatcherEvent());

        $this->assertSame(0, $called);
    }

    public function testDispatchWithAnExplicitEventNameDoesNotBreakClassNameMatching(): void
    {
        // 显式事件名只影响本次分发，按类名精确匹配的语义保持不变
        $dispatcher = new EventDispatcher();
        $called = [];
        $dispatcher->addListener(DispatcherEvent::class, static function () use (&$called): void {
            $called[] = 'class';
        });
        $dispatcher->addListener('custom.event', static function () use (&$called): void {
            $called[] = 'custom';
        });

        $dispatcher->dispatch(new DispatcherEvent());
        $this->assertSame(['class'], $called);

        $dispatcher->dispatch(new DispatcherEvent(), 'custom.event');
        $this->assertSame(['class', 'custom'], $called);
    }

    public function testListenersAreCalledInPriorityOrder(): void
    {
        $dispatcher = new EventDispatcher();
        $order = [];
        $dispatcher->addListener(DispatcherEvent::class, static function () use (&$order): void {
            $order[] = 'low';
        }, -10);
        $dispatcher->addListener(DispatcherEvent::class, static function () use (&$order): void {
            $order[] = 'normal';
        });
        $dispatcher->addListener(DispatcherEvent::class, static function () use (&$order): void {
            $order[] = 'high';
        }, 100);

        $dispatcher->dispatch(new DispatcherEvent());

        $this->assertSame(['high', 'normal', 'low'], $order);
    }

    public function testEveryListenerOfTheSameEventIsCalled(): void
    {
        $dispatcher = new EventDispatcher();
        $called = [];
        $dispatcher->addListener(DispatcherEvent::class, static function () use (&$called): void {
            $called[] = 'a';
        });
        $dispatcher->addListener(DispatcherEvent::class, static function () use (&$called): void {
            $called[] = 'b';
        });

        $dispatcher->dispatch(new DispatcherEvent());

        $this->assertSame(['a', 'b'], $called);
    }

    public function testResetRemovesAllListeners(): void
    {
        $dispatcher = new EventDispatcher();
        $called = 0;
        $dispatcher->addListener(DispatcherEvent::class, static function () use (&$called): void {
            ++$called;
        });

        $dispatcher->reset();
        $dispatcher->dispatch(new DispatcherEvent());

        $this->assertSame(0, $called);
    }

    public function testResetKeepsDispatcherUsable(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->reset();

        $called = 0;
        $dispatcher->addListener(DispatcherEvent::class, static function () use (&$called): void {
            ++$called;
        });
        $dispatcher->dispatch(new DispatcherEvent());

        $this->assertSame(1, $called);
    }

    public function testGetDelegateEventDispatcherReturnsSymfonyDispatcher(): void
    {
        $dispatcher = new EventDispatcher();

        $this->assertInstanceOf(SymfonyEventDispatcher::class, $dispatcher->getDelegateEventDispatcher());
    }

    public function testImplementsPsrDispatcherAndRegistryInterfaces(): void
    {
        $dispatcher = new EventDispatcher();

        $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $this->assertInstanceOf(EventRegistryInterface::class, $dispatcher);
    }
}

class DispatcherEvent
{
}

class OtherDispatcherEvent
{
}

class ParentDispatcherEvent
{
}

class ChildDispatcherEvent extends ParentDispatcherEvent
{
}
