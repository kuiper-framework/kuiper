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

/**
 * 带 #[EventListener] 标记的监听器：事件名写在 attribute 上.
 */
#[EventListener(HelloEvent::class)]
class HelloListener
{
    public function __invoke(HelloEvent $event): void
    {
        $event->byAttribute = true;
    }
}
