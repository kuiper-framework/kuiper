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

namespace kuiper\task\fixture;

use kuiper\task\TaskEvent;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * 记录型事件总线（测试替身）：记录派发过的事件，并按需把 TaskEvent
 * 转发给队列分发（模拟框架 TaskEventListener 在总线上的行为）.
 */
final class RecordingEventDispatcher implements EventDispatcherInterface
{
    /**
     * @var list<object>
     */
    public array $events = [];

    /**
     * @var \Closure(object): void|null
     */
    private ?\Closure $taskEventHandler;

    /**
     * @var \Closure(object): void|null
     */
    private ?\Closure $thrower;

    public function __construct(?\Closure $taskEventHandler = null, ?\Closure $thrower = null)
    {
        $this->taskEventHandler = $taskEventHandler;
        $this->thrower = $thrower;
    }

    public function dispatch(object $event): object
    {
        if (null !== $this->thrower) {
            ($this->thrower)($event);
        }
        $this->events[] = $event;
        if ($event instanceof TaskEvent && null !== $this->taskEventHandler) {
            ($this->taskEventHandler)($event);
        }

        return $event;
    }

    /**
     * @return list<object>
     */
    public function eventsOfType(string $class): array
    {
        return array_values(array_filter($this->events, static fn (object $event): bool => $event instanceof $class));
    }
}
