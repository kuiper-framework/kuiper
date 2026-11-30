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

use kuiper\event\InMemoryEventDispatcher;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * InMemoryEventDispatcher 只记录被分发的事件，不执行任何监听器.
 */
class InMemoryEventDispatcherTest extends TestCase
{
    public function testDispatchRecordsTheEvent(): void
    {
        $dispatcher = new InMemoryEventDispatcher();
        $event = new InMemoryEvent();

        $returned = $dispatcher->dispatch($event);

        $this->assertSame($event, $returned);
        $this->assertSame([$event], $dispatcher->getEvents());
    }

    public function testDispatchRecordsEventsInOrder(): void
    {
        $dispatcher = new InMemoryEventDispatcher();
        $first = new InMemoryEvent();
        $second = new InMemoryEvent();

        $dispatcher->dispatch($first);
        $dispatcher->dispatch($second);

        $this->assertSame([$first, $second], $dispatcher->getEvents());
    }

    public function testClearRemovesRecordedEvents(): void
    {
        $dispatcher = new InMemoryEventDispatcher();
        $dispatcher->dispatch(new InMemoryEvent());
        $dispatcher->clear();

        $this->assertSame([], $dispatcher->getEvents());
    }

    public function testImplementsPsrDispatcherInterface(): void
    {
        $this->assertInstanceOf(EventDispatcherInterface::class, new InMemoryEventDispatcher());
    }
}

class InMemoryEvent
{
}
