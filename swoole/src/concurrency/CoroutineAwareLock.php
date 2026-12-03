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

namespace kuiper\swoole\concurrency;

use kuiper\swoole\coroutine\Channel;
use kuiper\swoole\coroutine\Coroutine;
use kuiper\swoole\SwooleHelper;

/**
 * 协程感知的混合锁：协程内走 Channel 信号量，非协程走线程级 SwooleLock.
 *
 * Swoole\Lock（SWOOLE_MUTEX）是线程级原语：协程内 lock() 等待时冻结整个
 * worker 线程而非挂起当前协程。若持锁协程在临界区内让出（如
 * SingleConnectionPool 双检锁里连接工厂建连的 IO 等待、日志落盘），调度器
 * 已冻结、持锁协程永不再被调度回来，其他协程的 lock() 随之永久阻塞——
 * 全 worker 死锁。协程路径改用容量 1 的 Swoole\Coroutine\Channel 作信号量：
 * 满通道 push 只挂起当前协程，unlock 时 pop 腾位并按 FIFO 唤醒等待者，
 * 等待天然公平，且持锁期间可安全让出。
 *
 * 线程级原语保留给非协程形态（扩展加载但调用发生在协程外），语义与既有
 * SwooleLock 一致。选择在每次 lock()/unlock() 时按当前执行上下文动态判定，
 * 而非构造时定型：池可能构造于非协程上下文（DI 初始化）、使用于请求协程。
 *
 * 约束：实例不可跨线程共享；同一实例的并发争用不得混用协程与非协程路径
 * （两套原语互不感知。单线程内协程与同步代码不会真正并发执行，该混用仅
 * 可能出现在跨线程场景，而跨线程本就不在本锁支持范围内）。与线程 mutex
 * 一样不支持同协程重入——重入会在满通道上挂起自己。
 */
final class CoroutineAwareLock implements LockInterface
{
    private ?LockInterface $threadLock = null;

    private ?Channel $coroutineLock = null;

    public function lock(): bool
    {
        if (Coroutine::isEnabled()) {
            // push 成功即获得锁；通道已满时挂起当前协程（协程安全等待）
            return $this->getCoroutineLock()->push(1);
        }

        return $this->getThreadLock()->lock();
    }

    public function unlock(): bool
    {
        if (Coroutine::isEnabled()) {
            // 腾出通道容量，唤醒一个等待中的协程完成其 push
            $this->getCoroutineLock()->pop();

            return true;
        }

        return $this->getThreadLock()->unlock();
    }

    /**
     * @deprecated 参见 LockInterface::trylock()
     */
    public function trylock(): bool
    {
        if (Coroutine::isEnabled()) {
            $lock = $this->getCoroutineLock();

            // 非阻塞尝试：空通道判断与 push 之间只有内存操作、无让出点，
            // 同线程协程不可能在此窗口切入，不存在竞态（不能用
            // push($data, 0) 表达非阻塞——实测 timeout=0 在满通道上同样挂起）
            return 0 === $lock->size() && $lock->push(1);
        }

        return $this->getThreadLock()->trylock();
    }

    private function getCoroutineLock(): Channel
    {
        if (null === $this->coroutineLock) {
            $this->coroutineLock = new Channel(1);
        }

        return $this->coroutineLock;
    }

    private function getThreadLock(): LockInterface
    {
        if (null === $this->threadLock) {
            SwooleHelper::requireSwoole();
            $this->threadLock = new SwooleLock();
        }

        return $this->threadLock;
    }
}
