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
 * 支持「自定义事件名」的分发器.
 *
 * PSR-14 的 {@see EventDispatcherInterface::dispatch()} 只能按事件的精确类名分发，
 * 没有事件名参数；而 application.listeners 里 map 形式配置的自定义事件名
 * 需要按名字触发。PSR-14 是第三方实现者依赖的接口，不能加参数（那是 BC 变更），
 * 因此这里提供一个**可选的**能力接口：
 *
 * - 实现本接口不破坏任何既有实现者（没有实现它的类依然合法）；
 * - 需要自定义事件名的调用方按本接口注入即可在静态类型上安全调用，
 *   不必依赖 `dispatch($event, $name)` 这种 PSR-14 接口之外的额外参数。
 *
 * 按事件类名精确匹配的语义不变：本接口只是额外提供「按名字分发」的入口。
 */
interface NamedEventDispatcherInterface extends EventDispatcherInterface
{
    /**
     * 按指定的事件名分发事件.
     *
     * 事件名不能为空：为空时按 PSR-14 语义使用事件的精确类名，
     * 应当直接调用 {@see EventDispatcherInterface::dispatch()}.
     *
     * @param object $event     事件对象
     * @param string $eventName 事件名
     */
    public function dispatchNamed(object $event, string $eventName): object;
}
