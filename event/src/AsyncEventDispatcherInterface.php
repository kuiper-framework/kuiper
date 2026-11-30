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
 * @deprecated v0.9 起异步事件体系已移除（AsyncEventDispatcher / AsyncEventTask 不再提供），
 *             容器中不再有该接口的绑定，实现类无法被自动装配。
 *             请改用同步 dispatch()，或自行实现异步任务队列。
 */
interface AsyncEventDispatcherInterface extends EventDispatcherInterface
{
    /**
     * @param object $event
     */
    public function dispatchAsync(object $event): void;
}
