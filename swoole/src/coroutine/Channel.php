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

use Swoole\Coroutine\Channel as SwooleChannel;

class Channel implements ChannelInterface
{
    private readonly SwooleChannel $channel;

    /**
     * Channel constructor.
     */
    public function __construct(int $size)
    {
        $this->channel = new SwooleChannel($size);
    }

    /**
     * {@inheritdoc}
     */
    public function push($data, ?float $timeout = null): bool
    {
        $result = null === $timeout
            ? $this->channel->push($data)
            : $this->channel->push($data, $timeout);

        return true === $result;
    }

    /**
     * {@inheritdoc}
     */
    public function pop(?float $timeout = null)
    {
        if (null === $timeout) {
            return $this->channel->pop();
        }

        return $this->channel->pop($timeout);
    }

    public function size(): int
    {
        // Swoole Channel::length() 运行时恒为 int；扩展类不在 phpstan 分析上下文，
        // 这里用 @var 声明类型（替代针对不可能状态的 is_int 防御分支）
        /** @var int $size */
        $size = $this->channel->length();

        return $size;
    }

    /**
     * 等待从通道取数据的协程数量.
     *
     * 对应 Swoole Channel::stats() 的 consumer_num：
     * 连接池场景下即「正在等待可用连接」的协程数.
     */
    public function waitingConsumers(): int
    {
        /** @var array{consumer_num?: int} $stats */
        $stats = $this->channel->stats();

        return $stats['consumer_num'] ?? 0;
    }
}
