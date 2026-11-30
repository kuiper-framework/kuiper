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
 * 测试用事件（第二个事件类型，用于验证订阅者可以监听多个事件）.
 */
class OtherEvent
{
    /**
     * 只有订阅了该事件的监听器才会置位.
     */
    public bool $bySubscriber = false;

    /**
     * 只监听 HelloEvent 的监听器不应置位.
     */
    public bool $byAttribute = false;

    public bool $byListenerInterface = false;
}
