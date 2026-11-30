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
                if ($registry instanceof EventDispatcher) {
                    $registry->reset();
                }
                $this->registerListeners($container, $registry);
            }
        );
    }

    private function registerListeners(ContainerInterface $container, EventRegistryInterface $dispatcher): void
    {
        $logger = null;
        if ($container->has(LoggerFactoryInterface::class)) {
            /** @var LoggerFactoryInterface $loggerFactory */
            $loggerFactory = $container->get(LoggerFactoryInterface::class);
            $logger = $loggerFactory->create(__CLASS__);
        } elseif ($container->has(LoggerInterface::class)) {
            /** @var LoggerInterface $logger */
            $logger = $container->get(LoggerInterface::class);
        }

        /** @var ConfigInterface $config */
        $config = $container->get(ConfigInterface::class);
        $addListener = static function (?string $eventName, string|object $listener) use ($container, $logger, $dispatcher): void {
            $eventListener = is_string($listener) ? $container->get($listener) : $listener;
            $listenerName = is_object($listener) ? get_class($listener) : $listener;
            if ($eventListener instanceof EventListenerInterface) {
                $event = $eventListener->getSubscribedEvent();
                $dispatcher->addListener($event, $eventListener);
                $logger?->debug(static::TAG."add event listener {$listenerName} for {$event}");
            } elseif ($eventListener instanceof EventSubscriberInterface) {
                foreach ($eventListener->getSubscribedEvents() as $event) {
                    $dispatcher->addListener($event, $eventListener);
                    $logger?->debug(static::TAG."add event listener {$listenerName} for {$event}");
                }
            } elseif (is_string($eventName) && is_callable($eventListener)) {
                $dispatcher->addListener($eventName, $eventListener);
                $logger?->debug(static::TAG."add event listener {$listenerName} for {$eventName}");
            }
        };

        foreach (ComponentCollection::getComponents(EventListener::class) as $component) {
            /** @var EventListener $attribute */
            $attribute = $component->getComponentAttribute();
            $addListener($attribute->getEventName(), $component->getComponentClass()->getName());
        }
        foreach ((array) $config->get('application.bootstrap_listeners', []) as $key => $listener) {
            if (is_string($listener) || is_object($listener)) {
                $addListener(is_string($key) ? $key : null, $listener);
            }
        }
        foreach ((array) $config->get('application.listeners', []) as $key => $listener) {
            if (is_string($listener) || is_object($listener)) {
                $addListener(is_string($key) ? $key : null, $listener);
            }
        }
    }
}
