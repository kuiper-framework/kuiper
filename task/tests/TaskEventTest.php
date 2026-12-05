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

namespace kuiper\task;

use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\StubSwooleServer;
use PHPUnit\Framework\TestCase;

class TaskEventTest extends TestCase
{
    public function testHoldsTaskContext(): void
    {
        $task = new FooTask('hello');
        $event = new TaskEvent(7, 3, $task);

        self::assertSame(7, $event->getTaskId());
        self::assertSame(3, $event->getFromWorkerId());
        self::assertSame($task, $event->getData());
        self::assertFalse($event->isPropagationStopped(), '默认可继续传播');
        $event->stopPropagation();
        self::assertTrue($event->isPropagationStopped());
    }

    public function testServerAccessBeforeSetThrows(): void
    {
        $event = new TaskEvent(1, 0, new FooTask('x'));

        $this->expectException(\LogicException::class);
        $event->getServer();
    }

    /**
     * @requires extension swoole
     */
    public function testServerRoundtrip(): void
    {
        $event = new TaskEvent(1, 0, new FooTask('x'));
        $server = StubSwooleServer::shared();
        $event->setServer($server);

        self::assertSame($server, $event->getServer());
    }
}
