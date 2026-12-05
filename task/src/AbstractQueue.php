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

namespace kuiper\task;

use kuiper\task\attribute\TaskProcessor;
use kuiper\task\exception\TaskProcessorNotFoundException;
use kuiper\task\exception\UnsupportedCapabilityException;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

/**
 * 任务队列公共基类：处理器注册表与分发逻辑，驱动无关.
 *
 * 投递（{@see QueueInterface::put()}）与结果回传由各驱动子类实现；
 * 处理器查找顺序集中在此：
 *  1. registerProcessor() 显式注册的表（TaskConfiguration 按
 *     #[TaskProcessor] 标注在装配时批量注册）；
 *  2. 任务类上的 #[TaskProcessor(name: ...)] attribute（惰性反射）；
 *  3. 约定类名：{任务类名}Processor。
 *
 * 异常语义（v0.9 P1 起）：dispatch() 不再吞噬异常——处理器抛出的
 * {@see exception\RetryException} 与其他异常向上传播，由各驱动消费端
 * 统一处置（重试 / 毒任务兜底）；swoole 驱动的消费端在
 * SwooleTaskServerExtension 捕获（进程内通道无重试语义，保持记录后
 * 丢弃）.
 */
abstract class AbstractQueue implements QueueInterface, DispatcherInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    protected const TAG = '['.__CLASS__.'] ';

    /**
     * 驱动名（能力错配异常信息与装配日志用），与 TaskDrivers 的常量值一致.
     */
    public const DRIVER_NAME = 'abstract';

    /**
     * @var array<string, ProcessorInterface>
     */
    private array $processors = [];

    protected ?ContainerInterface $container = null;

    /**
     * 处理器按类名惰性从容器解析时需要容器引用.
     */
    public function setContainer(ContainerInterface $container): void
    {
        $this->container = $container;
    }

    /**
     * 注册任务类与处理器的映射；$handler 为类名时惰性从容器解析.
     */
    public function registerProcessor(string $taskClass, string|ProcessorInterface $handler): void
    {
        if (\is_string($handler)) {
            if (!isset($this->container)) {
                throw new \InvalidArgumentException('container not set');
            }
            $handler = $this->container->get($handler);
        }
        if (!$handler instanceof ProcessorInterface) {
            throw new \InvalidArgumentException("task handler '".get_debug_type($handler)."' should implement ".ProcessorInterface::class);
        }
        $this->processors[$taskClass] = $handler;
    }

    public function dispatch(TaskEvent $event): void
    {
        $task = $event->getData();
        if (!$task instanceof TaskInterface) {
            throw new TaskProcessorNotFoundException('Task data '.get_debug_type($task).' is not a '.TaskInterface::class);
        }
        $task->setTaskEvent($event);
        $processor = $this->getProcessor($task);

        $result = $processor->process($task);
        if (isset($result)) {
            $this->finishResult($event, $result);
        }
    }

    public function getProcessor(object $task): ProcessorInterface
    {
        $taskClass = get_class($task);
        if (isset($this->processors[$taskClass])) {
            return $this->processors[$taskClass];
        }

        $reflectionClass = new \ReflectionClass($taskClass);
        $attributes = $reflectionClass->getAttributes(TaskProcessor::class);
        if (\count($attributes) > 0) {
            /** @var TaskProcessor $attribute */
            $attribute = $attributes[0]->newInstance();
            $this->registerProcessor($taskClass, $attribute->getName());

            return $this->processors[$taskClass];
        }

        $handler = $taskClass.'Processor';
        if (class_exists($handler)) {
            $this->registerProcessor($taskClass, $handler);

            return $this->processors[$taskClass];
        }

        throw new TaskProcessorNotFoundException('Cannot find task processor for task '.$taskClass);
    }

    /**
     * 投递期能力错配 fail-fast：对照 {@see capabilities()} 校验
     * PutOptions 各选项，不支持的选项非默认值即抛
     * {@see UnsupportedCapabilityException}（各驱动 put() 开头调用）.
     */
    protected function assertPutOptions(PutOptions $options): void
    {
        $capabilities = $this->capabilities();
        foreach ([
            'delay' => 0 !== $options->delay && !$capabilities->delay,
            'priority' => null !== $options->priority && !$capabilities->priority,
            'tube' => PutOptions::DEFAULT_TUBE !== $options->tube && !$capabilities->tube,
            'ttr' => null !== $options->ttr && !$capabilities->ttr,
            'onFinish' => null !== $options->onFinish && !$capabilities->onFinish,
        ] as $capability => $violated) {
            if ($violated) {
                throw new UnsupportedCapabilityException($capability, static::DRIVER_NAME);
            }
        }
    }

    /**
     * 消费端分发入口：容器有事件总线时经总线分发（应用可挂 TaskEvent
     * 监听器前置拦截，框架的 TaskEventListener 转发回本队列），否则
     * 直调 {@see dispatch()} 兜底（对照 SwooleTaskServerExtension）.
     *
     * 处理器异常沿调用链向上传播，由驱动消费端统一处置.
     */
    protected function dispatchEvent(TaskEvent $event): void
    {
        $container = $this->container;
        if (null !== $container && $container->has(EventDispatcherInterface::class)) {
            $dispatcher = $container->get(EventDispatcherInterface::class);
            if ($dispatcher instanceof EventDispatcherInterface) {
                $dispatcher->dispatch($event);

                return;
            }
        }
        $this->dispatch($event);
    }

    /**
     * 生命周期事件派发（{@see event\TaskProcessedEvent} /
     * {@see event\TaskFailedEvent}）：容器有事件总线时经总线分发.
     *
     * 通知型事件：无总线则跳过；监听器异常吞掉记日志（事件订阅方的
     * 故障不能反过来影响消费处置流程——对照 job-queue 的失败上报
     * 监听器语义）.
     */
    protected function dispatchConsumerEvent(object $event): void
    {
        $container = $this->container;
        if (null === $container || !$container->has(EventDispatcherInterface::class)) {
            return;
        }
        $dispatcher = $container->get(EventDispatcherInterface::class);
        if (!$dispatcher instanceof EventDispatcherInterface) {
            return;
        }
        try {
            $dispatcher->dispatch($event);
        } catch (\Throwable $e) {
            $this->logger?->warning(static::TAG.'consumer event {event} dispatch failed: {message}', [
                'event' => get_class($event),
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 处理结果回传：swoole 驱动经 server->finish() 回传来源 worker；
     * 进程文件驱动无回传通道，由子类各自实现.
     */
    abstract protected function finishResult(TaskEvent $event, mixed $result): void;
}
