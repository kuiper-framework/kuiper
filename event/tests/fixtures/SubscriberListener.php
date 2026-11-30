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

namespace kuiper\event\fixtures;

use kuiper\event\attribute\EventListener;
use kuiper\event\EventSubscriberInterface;

/**
 * 实现 EventSubscriberInterface 的监听器：一个监听器订阅多个事件.
 */
#[EventListener]
class SubscriberListener implements EventSubscriberInterface
{
    public function __invoke(object $event): void
    {
        if ($event instanceof HelloEvent) {
            $event->bySubscriber = true;
        }
        if ($event instanceof OtherEvent) {
            $event->bySubscriber = true;
        }
    }

    /**
     * @return string[]
     */
    public function getSubscribedEvents(): array
    {
        return [HelloEvent::class, OtherEvent::class];
    }
}
