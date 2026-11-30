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
use kuiper\event\EventListenerInterface;

/**
 * 实现 EventListenerInterface 的监听器：事件名由 getSubscribedEvent() 给出.
 */
#[EventListener]
class SubscribedListener implements EventListenerInterface
{
    public function __invoke(object $event): void
    {
        if ($event instanceof HelloEvent) {
            $event->byListenerInterface = true;
        }
    }

    public function getSubscribedEvent(): string
    {
        return HelloEvent::class;
    }
}
