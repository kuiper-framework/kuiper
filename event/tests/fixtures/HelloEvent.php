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

/**
 * 测试用事件.
 *
 * 用不同的标记位区分"哪个监听器处理了它"，避免依赖静态计数器.
 */
class HelloEvent
{
    /**
     * 由 #[EventListener(HelloEvent::class)] 标注的监听器置位.
     */
    public bool $byAttribute = false;

    /**
     * 由实现 EventListenerInterface 的监听器置位.
     */
    public bool $byListenerInterface = false;

    /**
     * 由实现 EventSubscriberInterface 的监听器置位.
     */
    public bool $bySubscriber = false;
}
