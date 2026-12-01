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

namespace kuiper\swoole\coroutine;

class SplQueueChannel implements ChannelInterface
{
    /**
     * @var \SplQueue<mixed>
     */
    private $queue;

    /**
     * SplQueueChannel constructor.
     */
    public function __construct()
    {
        $this->queue = new \SplQueue();
    }

    /**
     * {@inheritdoc}
     */
    public function push($data, ?float $timeout = null): bool
    {
        $this->queue->push($data);

        return true;
    }

    /**
     * {@inheritdoc}
     *
     * 非协程环境没有可挂起的消费者，只能轮询等待：连接池传入
     * waitTimeout 时，连接耗尽应在等待该时长后才失败，而不是立即失败。
     * 未传超时（null）保持非阻塞语义，队列空立即返回 false。
     */
    public function pop(?float $timeout = null)
    {
        if (null === $timeout) {
            if (0 === $this->queue->count()) {
                return false;
            }

            return $this->queue->shift();
        }

        $deadline = microtime(true) + $timeout;
        while (0 === $this->queue->count()) {
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(10_000);
        }

        return $this->queue->shift();
    }

    public function size(): int
    {
        return $this->queue->count();
    }

    /**
     * 非协程环境 pop 不阻塞等待，等待消费者恒为 0.
     */
    public function waitingConsumers(): int
    {
        return 0;
    }
}
