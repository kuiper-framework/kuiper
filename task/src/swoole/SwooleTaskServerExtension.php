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

namespace kuiper\task\swoole;

use kuiper\runtime\SwooleServerExtension;
use kuiper\task\DispatcherInterface;
use kuiper\task\TaskEvent;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * task 包的 Swoole 服务器扩展点实现.
 *
 * SWOOLE_TASK_WORKER_NUM>0 时由 TaskConfiguration 注册为 bean，
 * SwooleHttpRunner 经 Runtime 探测接入：
 *
 * - server 设置并入 task_worker_num；
 * - configure() 挂 onTask / onFinish 回调：onTask 在 task worker 进程
 *   内把任务包装成 {@see TaskEvent} 走容器的事件分发器（框架的
 *   TaskEventListener 转发到 Queue 分发，应用可挂自己的 TaskEvent
 *   监听器前置处理，与 v0.8 语义一致）；容器没有事件组件时直接
 *   调用 DispatcherInterface 兜底；
 * - onWorkerStart() 把本进程的 Swoole\Server 登记到
 *   {@see SwooleServerRegistry}，供 HTTP worker 投递 / task worker
 *   回传结果使用.
 */
class SwooleTaskServerExtension implements SwooleServerExtension
{
    use LoggerAwareTrait;

    public function __construct(
        private readonly int $taskWorkerNum,
        private readonly ContainerInterface $container,
    ) {
        $this->setLogger(new NullLogger());
        if ($container->has(LoggerInterface::class)) {
            $logger = $container->get(LoggerInterface::class);
            if ($logger instanceof LoggerInterface) {
                $this->setLogger($logger);
            }
        }
    }

    public function getServerSettings(): array
    {
        return ['task_worker_num' => $this->taskWorkerNum];
    }

    public function configure(object $server, \Closure $containerAccessor): void
    {
        if (!$server instanceof \Swoole\Server) {
            throw new \InvalidArgumentException('SwooleTaskServerExtension expects a Swoole\Server, got '.get_debug_type($server));
        }

        $server->on('task', function (\Swoole\Server $server, int $taskId, int $srcWorkerId, mixed $data) use ($containerAccessor): void {
            SwooleServerRegistry::setServer($server);
            $event = new TaskEvent($taskId, $srcWorkerId, $data);
            $event->setServer($server);

            try {
                $container = $containerAccessor();
                if ($container->has(EventDispatcherInterface::class)) {
                    /** @var EventDispatcherInterface $dispatcher */
                    $dispatcher = $container->get(EventDispatcherInterface::class);
                    $dispatcher->dispatch($event);
                } else {
                    // 未安装 kuiper/event 时直接分发，保证任务仍可消费
                    $dispatcher = $container->get(DispatcherInterface::class);
                    if (!$dispatcher instanceof DispatcherInterface) {
                        throw new \LogicException('Container entry '.DispatcherInterface::class.' is not a DispatcherInterface');
                    }
                    $dispatcher->dispatch($event);
                }
            } catch (\Throwable $e) {
                // swoole 进程内通道无重试语义（v0.9 P1 起 dispatch 异常
                // 传播、由各驱动消费端统一处置）：本驱动消费端保持
                // 「记录后丢弃」——RetryException 在此等价普通失败
                $this->logger?->error('['.static::class."] task $taskId dispatch error: ".$e->getMessage(), [
                    'exception' => get_class($e),
                    'taskId' => $taskId,
                ]);
            }
        });

        $server->on('finish', function (\Swoole\Server $server, int $taskId, mixed $data): void {
            $this->logger?->debug('['.static::class."] task $taskId finished", ['result' => $data]);
        });
    }

    public function onWorkerStart(object $server, int $workerId, bool $taskWorker): void
    {
        if (!$server instanceof \Swoole\Server) {
            throw new \InvalidArgumentException('SwooleTaskServerExtension expects a Swoole\Server, got '.get_debug_type($server));
        }
        SwooleServerRegistry::setServer($server);
    }
}
