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

use kuiper\event\EventRegistryInterface;
use kuiper\event\NullEventDispatcher;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * NullEventDispatcher 是"什么都不做"的分发器.
 *
 * 用于没有事件模块的最小装配：注册监听器被丢弃，dispatch 原样返回事件.
 */
class NullEventDispatcherTest extends TestCase
{
    public function testDispatchReturnsTheEventWithoutCallingListeners(): void
    {
        $dispatcher = new NullEventDispatcher();
        $called = 0;
        $dispatcher->addListener(NullEvent::class, static function () use (&$called): void {
            ++$called;
        });

        $event = new NullEvent();
        $this->assertSame($event, $dispatcher->dispatch($event));
        $this->assertSame(0, $called);
    }

    public function testAddListenerIsIgnored(): void
    {
        $dispatcher = new NullEventDispatcher();

        // 不抛异常，也不注册任何监听器
        $dispatcher->addListener(NullEvent::class, static function (): void {
        });

        $this->assertTrue(true);
    }

    public function testResetIsSafe(): void
    {
        $dispatcher = new NullEventDispatcher();

        $dispatcher->reset();

        $this->assertTrue(true);
    }

    public function testImplementsPsrDispatcherAndRegistryInterfaces(): void
    {
        $dispatcher = new NullEventDispatcher();

        $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $this->assertInstanceOf(EventRegistryInterface::class, $dispatcher);
    }
}

class NullEvent
{
}
