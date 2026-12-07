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

namespace kuiper\task\fixture;

/**
 * Swoole\Server 测试桩：记录 task()/finish() 调用，finish 不做进程间传输.
 *
 * Swoole 限制同一进程只能创建一个 Server 实例，测试统一走 shared()
 * 单例，各测试用 resetCalls() 清空记录.
 */
class StubSwooleServer extends \Swoole\Server
{
    private static ?self $instance = null;

    /**
     * @var list<array{data: mixed, workerId: int, finishCallback: callable|null}>
     */
    public array $taskCalls = [];

    /**
     * @var list<mixed>
     */
    public array $finishCalls = [];

    /**
     * 模拟 server 未运行 / 无可用 task worker：task() 返回 false.
     */
    public bool $taskReturnsFalse = false;

    public static function shared(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * 构造仅初始化对象，不监听端口（listen 发生在 start()）.
     */
    private function __construct()
    {
        parent::__construct('127.0.0.1', 0, SWOOLE_PROCESS, SWOOLE_SOCK_TCP);
    }

    public function resetCalls(): void
    {
        $this->taskCalls = [];
        $this->finishCalls = [];
        $this->taskReturnsFalse = false;
    }

    public function task(mixed $data, int $taskWorkerIndex = -1, ?callable $finishCallback = null): int|false
    {
        $this->taskCalls[] = ['data' => $data, 'workerId' => $taskWorkerIndex, 'finishCallback' => $finishCallback];

        return $this->taskReturnsFalse ? false : count($this->taskCalls);
    }

    public function finish(mixed $data): bool
    {
        $this->finishCalls[] = $data;

        return true;
    }
}
