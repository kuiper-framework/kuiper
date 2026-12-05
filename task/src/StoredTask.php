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

/**
 * 持久化驱动的任务信封：任务本体 + 驱动元数据.
 *
 * 进程文件驱动的队列行格式为 `base64(serialize(StoredTask))`；
 * 重试计数（attempts）与延迟到期时间（availableAt）是驱动私有
 * 元数据，借信封一起 serialize，行解析保持"一行 = 一次解码"的
 * 单一协议（损坏检测统一走 unserialize 失败）.
 *
 * beanstalkd 驱动不用信封：队列数据是纯 `serialize(task)`，重试
 * 计数与延迟分别由 beanstalkd 原生的 releases 计数与 delayed
 * 状态承接，无需自建元数据.
 *
 * 内部协议类：不属于组件公共 API，跨版本行格式不保证兼容
 * （组件随框架同版本演进）.
 */
final class StoredTask
{
    public function __construct(
        public readonly TaskInterface $task,
        /**
         * 延迟到期时间戳（time()）；0 表示立即可消费.
         */
        public readonly int $availableAt = 0,
        /**
         * 已重试次数（RetryException 重入队计数，从 0 起）.
         */
        public readonly int $attempts = 0,
    ) {
    }

    /**
     * 当前时间是否已可消费.
     */
    public function isAvailableAt(int $now): bool
    {
        return $this->availableAt <= $now;
    }

    /**
     * 重试后的新信封：计数 +1、按退避延迟重新计算到期时间.
     */
    public function withRetry(int $retryDelay, int $now): self
    {
        return new self($this->task, $now + $retryDelay, $this->attempts + 1);
    }
}
