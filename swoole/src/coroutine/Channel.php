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
    /**
     * @var SwooleChannel
     */
    private $channel;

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
        $size = $this->channel->length();

        return is_int($size) ? $size : 0;
    }

    /**
     * 等待从通道取数据的协程数量.
     *
     * 对应 Swoole Channel::stats() 的 consumer_num：
     * 连接池场景下即「正在等待可用连接」的协程数.
     */
    public function waitingConsumers(): int
    {
        $stats = $this->channel->stats();
        if (!is_array($stats)) {
            return 0;
        }
        $waiting = $stats['consumer_num'] ?? 0;

        return is_numeric($waiting) ? (int) $waiting : 0;
    }
}
