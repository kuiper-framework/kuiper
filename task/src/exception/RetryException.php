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

namespace kuiper\task\exception;

/**
 * 重试异常：任务处理器显式声明"本次处理失败，稍后重试".
 *
 * 消费框架层的统一重试机制（与存储后端无关）：处理器抛出本异常后，
 * 消费端把任务重新放回队列并计数——
 *  - beanstalkd 驱动：release + 原生 releases 计数，超过 maxRetries 埋葬（bury）；
 *  - 进程文件驱动：任务行写回队列（携带 attempts 计数），超过 maxRetries
 *    落入失败队列文件.
 *
 * 未抛本异常的处理失败按毒任务兜底处置（beanstalkd bury / 文件驱动
 * 失败队列文件），不自动重试.
 */
class RetryException extends \RuntimeException
{
    public function __construct(
        /**
         * 重试退避秒数（beanstalkd 映射 release delay / 文件驱动
         * 映射 availableAt）.
         */
        private readonly int $delay = 60,
        /**
         * 重试上限：额外重试的最大次数，超过后任务按失败处置.
         */
        private readonly int $maxRetries = 3,
    ) {
        parent::__construct(sprintf('Task retry requested (delay: %ds, max retries: %d)', $delay, $maxRetries));
    }

    public function getDelay(): int
    {
        return $this->delay;
    }

    public function getMaxRetries(): int
    {
        return $this->maxRetries;
    }
}
