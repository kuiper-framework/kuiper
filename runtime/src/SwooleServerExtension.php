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

namespace kuiper\runtime;

use Psr\Container\ContainerInterface;

/**
 * SwooleHttpRunner 的服务器扩展点.
 *
 * runtime 包不依赖任何具体组件；需要给 Swoole server 增加能力
 * （如 task worker）的组件实现本接口注册为 bean，Runtime 在
 * SERVER_MODE=swoole 时从容器探测并注入 runner：
 *
 * - getServerSettings() 在 server->start() 前调用，返回值并入
 *   $server->set()（如 task_worker_num）；
 * - configure() 在回调注册阶段调用，实现方可挂 onTask/onFinish 等
 *   Swoole 事件回调。$containerAccessor 在每个 worker 进程的
 *   onWorkerStart 之后才可用，返回该 worker 进程内独立构建的容器
 *   （Swoole fork 后连接必须重建，各进程容器互不共享）。
 *
 * 未设置 SWOOLE_TASK_WORKER_NUM（或组件整体未安装）时容器里没有
 * 本接口的 bean，runner 行为与不装扩展点时完全一致。
 */
interface SwooleServerExtension
{
    /**
     * 返回并入 Swoole\Server->set() 的附加配置.
     *
     * @return array<string, mixed>
     */
    public function getServerSettings(): array;

    /**
     * 在 server->start() 前注册 Swoole 事件回调.
     *
     * @param object                         $server            Swoole\Server 实例
     * @param \Closure(): ContainerInterface $containerAccessor 取当前 worker 进程容器（onWorkerStart 完成后可用）
     */
    public function configure(object $server, \Closure $containerAccessor): void;

    /**
     * 每个进程（worker / task worker）onWorkerStart、应用容器构建完成后调用.
     *
     * 实现方可在此登记 $server（供本进程内的队列投递/finish 使用）、
     * 按 taskWorker 区分初始化逻辑。调用先于 WorkerStartEvent 分发，
     * 保证事件监听器里依赖的登记已就绪.
     *
     * @param object $server Swoole\Server 实例
     */
    public function onWorkerStart(object $server, int $workerId, bool $taskWorker): void;
}
