<?php

declare(strict_types=1);

namespace kuiper\event;

use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * 延迟注册事件监听器的分发器.
 *
 * v0.9 没有容器构建完成后的 boot 阶段，监听器改为首次 dispatch 时注册。
 * 这样监听器可以在自己的构造/注入过程中安全地获取已就绪的 dispatcher，
 * 避免 EventDispatcherAwareInterface 造成的硬循环依赖。
 */
final class LazyEventDispatcher implements EventDispatcherInterface, NamedEventDispatcherInterface
{
    private bool $initialized = false;

    /**
     * 初始化进行中，避免构造监听器时再次 dispatch 造成重复注册.
     */
    private bool $initializing = false;

    /**
     * @param \Closure(): void $initializer
     */
    public function __construct(
        private readonly EventDispatcherInterface $delegate,
        private readonly \Closure $initializer,
    ) {
    }

    /**
     * 分发事件.
     *
     * PSR-14 的 {@see EventDispatcherInterface::dispatch()} 没有事件名参数，
     * 需要按自定义事件名分发时请用 {@see NamedEventDispatcherInterface::dispatchNamed()}。
     *
     * @param string|null $eventName 事件名，null 时使用事件的类名
     */
    public function dispatch(object $event, ?string $eventName = null): object
    {
        $this->initialize();

        // 只有支持自定义事件名的分发器能接收事件名，PSR-14 的接口没有这个参数
        if (null !== $eventName && $this->delegate instanceof NamedEventDispatcherInterface) {
            return $this->delegate->dispatchNamed($event, $eventName);
        }

        return $this->delegate->dispatch($event);
    }

    /**
     * 按指定的事件名分发事件.
     *
     * 委托的分发器不支持自定义事件名时，回退为按事件类名分发
     * （与 dispatch() 带事件名但委托不支持时的行为一致）.
     */
    public function dispatchNamed(object $event, string $eventName): object
    {
        $this->initialize();

        if ($this->delegate instanceof NamedEventDispatcherInterface) {
            return $this->delegate->dispatchNamed($event, $eventName);
        }

        return $this->delegate->dispatch($event);
    }

    private function initialize(): void
    {
        if ($this->initialized || $this->initializing) {
            return;
        }

        $this->initializing = true;
        try {
            // 初始化成功后再置位；失败时保持未初始化，下次 dispatch 可重试
            ($this->initializer)();
            $this->initialized = true;
        } finally {
            $this->initializing = false;
        }
    }
}
