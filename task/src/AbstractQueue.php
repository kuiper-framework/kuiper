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
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

/**
 * 任务队列公共基类：处理器注册表与分发逻辑，驱动无关.
 *
 * 投递（{@see QueueInterface::put()}）与结果回传由各驱动子类实现；
 * 处理器查找与异常吞噬语义（v0.8 起逐句保持一致）集中在此：
 *
 * 处理器查找顺序：
 *  1. registerProcessor() 显式注册的表（TaskConfiguration 按
 *     #[TaskProcessor] 标注在装配时批量注册）；
 *  2. 任务类上的 #[TaskProcessor(name: ...)] attribute（惰性反射）；
 *  3. 约定类名：{任务类名}Processor。
 */
abstract class AbstractQueue implements QueueInterface, DispatcherInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    protected const TAG = '['.__CLASS__.'] ';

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
        try {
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
        } catch (\Throwable $e) {
            // 任务处理失败不能弄死消费进程：记录日志后继续消费后续任务
            $this->logger?->error(static::TAG.'dispatch error', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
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
     * 处理结果回传：swoole 驱动经 server->finish() 回传来源 worker；
     * 进程文件驱动无回传通道，由子类各自实现.
     */
    abstract protected function finishResult(TaskEvent $event, mixed $result): void;
}
