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

use function DI\factory;

use kuiper\di\BeanAwareInjection;
use kuiper\di\ComponentCollection;
use kuiper\di\ContainerBuilderAwareInterface;
use kuiper\di\ContainerBuilderAwareTrait;
use kuiper\di\DefinitionConfiguration;
use kuiper\event\attribute\EventListener;
use kuiper\helper\ConfigInterface;
use kuiper\logger\LoggerFactoryInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcher;
use Psr\Log\LoggerInterface;

/**
 * 事件系统配置.
 *
 * v0.9 没有 Swoole server 启动事件：监听器在第一次 dispatch 时注册，
 * 避免监听器在构造阶段依赖 dispatcher 造成的循环依赖。
 */
class EventConfiguration implements DefinitionConfiguration, ContainerBuilderAwareInterface
{
    use ContainerBuilderAwareTrait;

    protected const TAG = '['.__CLASS__.'] ';

    public function getDefinitions(): array
    {
        if (null === $this->containerBuilder) {
            throw new \LogicException('ContainerBuilder is not injected');
        }
        $this->containerBuilder->addBeanAwareInjection(BeanAwareInjection::create(EventDispatcherAwareInterface::class));

        return [
            EventRegistryInterface::class => factory(static fn (): EventRegistryInterface => new EventDispatcher()),
            PsrEventDispatcher::class => factory([$this, 'createEventDispatcher']),
            NamedEventDispatcherInterface::class => factory([$this, 'createNamedEventDispatcher']),
        ];
    }

    public function createEventDispatcher(ContainerInterface $container): PsrEventDispatcher
    {
        /** @var EventDispatcher $registry */
        $registry = $container->get(EventRegistryInterface::class);

        return new LazyEventDispatcher(
            $registry,
            function () use ($container, $registry): void {
                // 上一次初始化失败时可能已经注册了一部分监听器，先清空再注册，避免重复
                $registry->reset();
                $this->registerListeners($container, $registry);
            }
        );
    }

    /**
     * 自定义事件名分发器与 PSR-14 分发器是同一个实例（容器里的 LazyEventDispatcher），
     * 暴露成独立接口只是让「按事件名分发」在静态类型上可用.
     */
    public function createNamedEventDispatcher(ContainerInterface $container): NamedEventDispatcherInterface
    {
        $dispatcher = $container->get(PsrEventDispatcher::class);
        if (!$dispatcher instanceof NamedEventDispatcherInterface) {
            throw new \RuntimeException(sprintf('Event dispatcher %s does not support named dispatch', get_debug_type($dispatcher)));
        }

        return $dispatcher;
    }

    private function registerListeners(ContainerInterface $container, EventRegistryInterface $dispatcher): void
    {
        $logger = $this->createLogger($container);
        $addListener = $this->createAddListener($container, $dispatcher, $logger);

        $this->registerComponentListeners($addListener);
        $this->registerConfiguredListeners($container, $addListener);
    }

    /**
     * 解析监听器工厂可用的 logger：优先 LoggerFactory（按类名过滤级别），回退容器里的 LoggerInterface.
     */
    private function createLogger(ContainerInterface $container): ?LoggerInterface
    {
        if ($container->has(LoggerFactoryInterface::class)) {
            /** @var LoggerFactoryInterface $loggerFactory */
            $loggerFactory = $container->get(LoggerFactoryInterface::class);

            return $loggerFactory->create(__CLASS__);
        }
        if ($container->has(LoggerInterface::class)) {
            /** @var LoggerInterface $logger */
            $logger = $container->get(LoggerInterface::class);

            return $logger;
        }

        return null;
    }

    /**
     * 把「解析监听器 → 注册到分发器 → 记日志」收敛成单个注册回调.
     *
     * @return \Closure(?string, string|object): void
     */
    private function createAddListener(ContainerInterface $container, EventRegistryInterface $dispatcher, ?LoggerInterface $logger): \Closure
    {
        return static function (?string $eventName, string|object $listener) use ($container, $dispatcher, $logger): void {
            $eventListener = is_string($listener) ? $container->get($listener) : $listener;
            $listenerName = is_object($listener) ? get_class($listener) : $listener;
            $registrations = self::resolveListenerRegistrations($eventName, $eventListener);
            if ([] === $registrations) {
                // 四条注册规则都不命中：不能静默丢弃，至少要留下痕迹
                $reason = null !== $eventName && !is_callable($eventListener) ? 'it is not callable' : 'it neither implements EventListenerInterface/EventSubscriberInterface nor is callable';
                self::reportSkippedListener($logger, $listenerName, $reason);

                return;
            }
            foreach ($registrations as [$event, $handler]) {
                $dispatcher->addListener($event, $handler);
                $logger?->debug(static::TAG."add event listener {$listenerName} for {$event}");
            }
        };
    }

    /**
     * 解析监听器应注册到的事件（可多个）与回调.
     *
     * 注册规则：显式给出事件名（attribute 上的事件名，或配置 map 的键）时以事件名为准，
     * 监听器必须是 callable；否则监听器需实现 EventListenerInterface（单事件）或
     * EventSubscriberInterface（多事件）。
     *
     * @return array<array{string, callable}> 空数组表示无法注册
     */
    private static function resolveListenerRegistrations(?string $eventName, mixed $eventListener): array
    {
        if (null !== $eventName) {
            return is_callable($eventListener) ? [[$eventName, $eventListener]] : [];
        }
        if ($eventListener instanceof EventListenerInterface) {
            return [[$eventListener->getSubscribedEvent(), $eventListener]];
        }
        if ($eventListener instanceof EventSubscriberInterface) {
            $registrations = [];
            foreach ($eventListener->getSubscribedEvents() as $event) {
                $registrations[] = [$event, $eventListener];
            }

            return $registrations;
        }

        return [];
    }

    /**
     * 注册 #[EventListener] 标注的组件.
     *
     * @param \Closure(?string, string|object): void $addListener
     */
    private function registerComponentListeners(\Closure $addListener): void
    {
        foreach (ComponentCollection::getComponents(EventListener::class) as $component) {
            /** @var EventListener $attribute */
            $attribute = $component->getComponentAttribute();
            $addListener($attribute->getEventName(), $component->getComponentClass()->getName());
        }
    }

    /**
     * 注册 application.listeners（及废弃别名 application.bootstrap_listeners）配置的监听器.
     *
     * @param \Closure(?string, string|object): void $addListener
     */
    private function registerConfiguredListeners(ContainerInterface $container, \Closure $addListener): void
    {
        /** @var ConfigInterface $config */
        $config = $container->get(ConfigInterface::class);
        // application.bootstrap_listeners 是 application.listeners 的历史遗留别名，
        // 两者语义完全相同，保留兼容但标记废弃
        $bootstrapListeners = (array) $config->get('application.bootstrap_listeners', []);
        if (!empty($bootstrapListeners)) {
            trigger_error(static::TAG.'application.bootstrap_listeners is deprecated, use application.listeners instead', \E_USER_DEPRECATED);
        }
        foreach ([$bootstrapListeners, (array) $config->get('application.listeners', [])] as $configured) {
            foreach ($configured as $key => $listener) {
                if (is_string($listener) || is_object($listener)) {
                    $addListener(is_string($key) ? $key : null, $listener);
                }
            }
        }
    }

    /**
     * 报告被丢弃的监听器，避免配置写错时没有任何提示.
     */
    private static function reportSkippedListener(?LoggerInterface $logger, string $listenerName, string $reason): void
    {
        $message = static::TAG."skip event listener {$listenerName}: {$reason}";
        if (null !== $logger) {
            $logger->warning($message);
        } else {
            error_log($message);
        }
    }
}
