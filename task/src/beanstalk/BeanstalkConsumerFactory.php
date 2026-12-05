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

namespace kuiper\task\beanstalk;

use kuiper\logger\LoggerFactoryInterface;
use kuiper\task\attribute\TaskProcessor;
use kuiper\task\BeanstalkQueue;
use kuiper\task\consumer\ConsumerFactoryInterface;
use kuiper\task\ConsumerInterface;
use kuiper\task\telemetry\TaskTelemetry;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * beanstalkd 驱动实例工厂（消费编排组件用）：按槽位（端点 × tube）
 * 构造独立的 {@see BeanstalkQueue}（实现 ConsumerInterface）.
 *
 * 只在 worker 子进程内被调用——连接类资源不跨 pcntl_fork 继承.
 */
final class BeanstalkConsumerFactory implements ConsumerFactoryInterface
{
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly ?FailRetry $failRetry = null,
        private readonly ?TaskTelemetry $telemetry = null,
    ) {
    }

    public function create(string $tube, string $host, int $port): ConsumerInterface
    {
        $queue = new BeanstalkQueue($host, $port, $tube, [], 5, $this->failRetry, $this->telemetry);
        $queue->setContainer($this->container);
        $queue->setLogger($this->resolveLogger());

        // 扫描 #[TaskProcessor] 标注，批量注册任务 → 处理器分发表
        // （与装配期的 beanstalkd 队列同一套处理器体系）
        foreach (\kuiper\di\ComponentCollection::getComponents(TaskProcessor::class) as $component) {
            /** @var TaskProcessor $attribute */
            $attribute = $component->getComponentAttribute();
            $queue->registerProcessor($component->getComponentClass()->getName(), $attribute->getName());
        }

        return $queue;
    }

    private function resolveLogger(): LoggerInterface
    {
        if ($this->container->has(LoggerFactoryInterface::class)) {
            /** @var LoggerFactoryInterface $loggerFactory */
            $loggerFactory = $this->container->get(LoggerFactoryInterface::class);

            return $loggerFactory->create(BeanstalkQueue::class);
        }
        if ($this->container->has(LoggerInterface::class)) {
            /** @var LoggerInterface $logger */
            $logger = $this->container->get(LoggerInterface::class);

            return $logger;
        }

        return new NullLogger();
    }
}
