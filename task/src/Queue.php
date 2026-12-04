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
use Psr\Log\NullLogger;

/**
 * 任务队列与分发器（swoole task 驱动）.
 *
 * HTTP worker 侧作为 {@see QueueInterface} 投递任务；
 * task worker 侧作为 {@see DispatcherInterface} 消费任务。
 * 两个角色共用同一实例（与 v0.8 一致），进程语义由 Swoole 保证。
 *
 * 处理器查找顺序（与 v0.8 一致）：
 *  1. registerProcessor() 显式注册的表（TaskConfiguration 按
 *     #[TaskProcessor] 标注在装配时批量注册）；
 *  2. 任务类上的 #[TaskProcessor(name: ...)] attribute（惰性反射）；
 *  3. 约定类名：{任务类名}Processor。
 */
class Queue implements QueueInterface, DispatcherInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    protected const TAG = '['.__CLASS__.'] ';

    /**
     * @var array<string, ProcessorInterface>
     */
    private array $processors = [];

    private ?ContainerInterface $container = null;

    public function __construct(private readonly \Swoole\Server $server)
    {
        $this->setLogger(new NullLogger());
    }

    /**
     * 处理器按类名惰性从容器解析时需要容器引用.
     */
    public function setContainer(ContainerInterface $container): void
    {
        $this->container = $container;
    }

    public function put(TaskInterface $task, int $workerId = -1, ?callable $onFinish = null): int
    {
        // 与 v0.8 一致：投递前先解析处理器，找不到立即失败而不是进队列后静默丢弃
        $this->getProcessor($task);

        $taskId = $this->server->task($task, $workerId, $onFinish);

        return \is_int($taskId) ? $taskId : 0;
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
                $this->server->finish($result);
            }
        } catch (\Throwable $e) {
            // 任务处理失败不能弄死 task worker 进程：记录日志后继续消费后续任务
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
}
