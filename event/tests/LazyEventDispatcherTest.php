<?php

declare(strict_types=1);

namespace kuiper\event\tests;

use kuiper\event\EventDispatcher;
use kuiper\event\LazyEventDispatcher;
use PHPUnit\Framework\TestCase;

class LazyEventDispatcherTest extends TestCase
{
    public function testListenersRegisteredOnlyOnFirstDispatch(): void
    {
        $registry = new EventDispatcher();
        $initialized = 0;
        $dispatcher = new LazyEventDispatcher(
            $registry,
            static function () use ($registry, &$initialized): void {
                ++$initialized;
                $registry->addListener(LazyEvent::class, static function (LazyEvent $event): void {
                    $event->handled = true;
                });
            }
        );

        $this->assertSame(0, $initialized);

        $event = new LazyEvent();
        $dispatcher->dispatch($event);
        $this->assertTrue($event->handled);
        $this->assertSame(1, $initialized);

        $dispatcher->dispatch(new LazyEvent());
        $this->assertSame(1, $initialized);
    }

    public function testDispatchDuringInitializationDoesNotReinitialize(): void
    {
        // 监听器在注册过程中再次 dispatch 时，不能重新执行初始化（否则会重复注册甚至无限递归）
        $registry = new EventDispatcher();
        $initialized = 0;
        $dispatcher = null;
        $dispatcher = new LazyEventDispatcher(
            $registry,
            static function () use ($registry, &$dispatcher, &$initialized): void {
                ++$initialized;
                $registry->addListener(LazyEvent::class, static function (LazyEvent $event): void {
                    $event->handled = true;
                });
                $dispatcher->dispatch(new LazyEvent());
            }
        );

        $dispatcher->dispatch(new LazyEvent());

        $this->assertSame(1, $initialized);
    }
}

class LazyEvent
{
    public bool $handled = false;
}
