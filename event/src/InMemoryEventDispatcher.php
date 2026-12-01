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

namespace kuiper\event;

use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * 只记录被分发事件、不执行任何监听器的分发器.
 *
 * 用于测试：断言某个事件是否被分发、分发了几次。
 */
class InMemoryEventDispatcher implements EventDispatcherInterface
{
    /**
     * @var object[]
     */
    private array $events = [];

    /**
     * {@inheritdoc}
     */
    public function dispatch(object $event): object
    {
        return $this->events[] = $event;
    }

    /**
     * @return array<mixed>
     */
    public function getEvents(): array
    {
        return $this->events;
    }

    public function clear(): void
    {
        $this->events = [];
    }
}
