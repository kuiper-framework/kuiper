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
use kuiper\event\StoppableEventTrait;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\StoppableEventInterface;

/**
 * StoppableEventTrait 提供 stopPropagation()/isPropagationStopped().
 *
 * 注意：Symfony 的分发器只对实现了 PSR-14 StoppableEventInterface 的事件
 * 才会真正中断后续监听器，仅使用本 trait 不会中断传播（见 report）.
 */
class StoppableEventTraitTest extends TestCase
{
    public function testPropagationIsNotStoppedByDefault(): void
    {
        $event = new PlainStoppableEvent();

        $this->assertFalse($event->isPropagationStopped());
    }

    public function testStopPropagationMarksTheEvent(): void
    {
        $event = new PlainStoppableEvent();
        $event->stopPropagation();

        $this->assertTrue($event->isPropagationStopped());
    }

    public function testStopPropagationInterruptsRemainingListeners(): void
    {
        $dispatcher = new EventDispatcher();
        $called = [];
        $dispatcher->addListener(PsrStoppableEvent::class, static function (PsrStoppableEvent $event) use (&$called): void {
            $called[] = 'first';
            $event->stopPropagation();
        });
        $dispatcher->addListener(PsrStoppableEvent::class, static function () use (&$called): void {
            $called[] = 'second';
        });

        $dispatcher->dispatch(new PsrStoppableEvent());

        $this->assertSame(['first'], $called);
    }

    public function testTraitAloneDoesNotInterruptRemainingListeners(): void
    {
        // 当前实现：trait 只提供方法，不自动实现 PSR-14 StoppableEventInterface，
        // 因此 Symfony 不会中断传播
        $dispatcher = new EventDispatcher();
        $called = [];
        $dispatcher->addListener(PlainStoppableEvent::class, static function (PlainStoppableEvent $event) use (&$called): void {
            $called[] = 'first';
            $event->stopPropagation();
        });
        $dispatcher->addListener(PlainStoppableEvent::class, static function () use (&$called): void {
            $called[] = 'second';
        });

        $dispatcher->dispatch(new PlainStoppableEvent());

        $this->assertSame(['first', 'second'], $called);
    }
}

class PlainStoppableEvent
{
    use StoppableEventTrait;
}

class PsrStoppableEvent implements StoppableEventInterface
{
    use StoppableEventTrait;
}
