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
 * trait 无法自动实现 PSR-14 的 StoppableEventInterface，
 * 但 kuiper 自己的分发器会识别事件上的 isPropagationStopped()，
 * 因此仅使用本 trait 也能中断后续监听器.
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

    public function testTraitAloneInterruptsRemainingListeners(): void
    {
        // trait 无法自动实现 PSR-14 的 StoppableEventInterface，
        // 但 kuiper 的分发器会识别事件上的 isPropagationStopped()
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

        $this->assertSame(['first'], $called);
    }

    public function testPropagationContinuesWhenStopPropagationIsNotCalled(): void
    {
        $dispatcher = new EventDispatcher();
        $called = [];
        $dispatcher->addListener(PlainStoppableEvent::class, static function () use (&$called): void {
            $called[] = 'first';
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
