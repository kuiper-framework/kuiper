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
use Psr\EventDispatcher\StoppableEventInterface;
use Symfony\Component\EventDispatcher\EventDispatcher as SymfonyEventDispatcher;

class EventDispatcher implements EventDispatcherInterface, NamedEventDispatcherInterface, EventRegistryInterface
{
    private SymfonyEventDispatcher $delegateEventDispatcher;

    public function __construct()
    {
        $this->delegateEventDispatcher = new SymfonyEventDispatcher();
    }

    /**
     * 分发事件.
     *
     * 事件名默认取事件的**精确类名**（不做父类/接口兜底），
     * 也可以显式指定事件名，用于 application.listeners 里 map 形式配置的自定义事件名.
     *
     * PSR-14 的 {@see EventDispatcherInterface::dispatch()} 没有事件名参数，
     * 需要按自定义事件名分发时请用 {@see NamedEventDispatcherInterface::dispatchNamed()}。
     *
     * @param string|null $eventName 事件名，null 时使用事件的类名
     */
    public function dispatch(object $event, ?string $eventName = null): object
    {
        if ('' === $eventName) {
            throw new \InvalidArgumentException('Event name must not be empty.');
        }
        $eventName ??= $event::class;
        // 这里自己遍历监听器而不是直接委托 Symfony 的 dispatch()，
        // 因为 Symfony 只认 PSR-14 的 StoppableEventInterface，
        // 仅使用 StoppableEventTrait 的事件无法中断传播.
        foreach ($this->delegateEventDispatcher->getListeners($eventName) as $listener) {
            /** @var callable(object, string, SymfonyEventDispatcher): mixed $listener */
            if ($this->isPropagationStopped($event)) {
                break;
            }
            $listener($event, $eventName, $this->delegateEventDispatcher);
        }

        return $event;
    }

    /**
     * 按指定的事件名分发事件.
     *
     * 事件名只影响本次分发，按类名精确匹配的语义保持不变。
     */
    public function dispatchNamed(object $event, string $eventName): object
    {
        if ('' === $eventName) {
            throw new \InvalidArgumentException('Event name must not be empty.');
        }

        return $this->dispatch($event, $eventName);
    }

    public function addListener(string $eventName, callable $listener, int $priority = 0): void
    {
        $this->delegateEventDispatcher->addListener($eventName, $listener, $priority);
    }

    public function reset(): void
    {
        $this->delegateEventDispatcher = new SymfonyEventDispatcher();
    }

    public function getDelegateEventDispatcher(): SymfonyEventDispatcher
    {
        return $this->delegateEventDispatcher;
    }

    /**
     * 事件是否已经停止传播.
     *
     * PSR-14 的 StoppableEventInterface 优先；
     * 只使用 StoppableEventTrait（无法自动实现接口）的事件按同名方法判断.
     */
    private function isPropagationStopped(object $event): bool
    {
        if ($event instanceof StoppableEventInterface) {
            return $event->isPropagationStopped();
        }
        // method_exists 对 private/protected 方法也返回 true，直接调用会 Error；
        // is_callable 从外部作用域判断，私有方法不会被误判
        if (is_callable([$event, 'isPropagationStopped'])) {
            return (bool) call_user_func([$event, 'isPropagationStopped']);
        }

        return false;
    }
}
