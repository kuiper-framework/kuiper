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

namespace kuiper\task\consumer;

/**
 * master 侧 worker 槽位：一个消费进程的完整定义（端点 × tube）.
 *
 * workerId 单调递增不复用，避免旧日志/事件按 id 归属错乱.
 */
final class WorkerSlot
{
    public function __construct(
        public readonly int $workerId,
        public readonly string $tube,
        public readonly string $host,
        public readonly int $port,
    ) {
    }

    /**
     * @return array{host: string, port: int}
     */
    public function endpoint(): array
    {
        return ['host' => $this->host, 'port' => $this->port];
    }

    public function __toString(): string
    {
        return "{$this->host}:{$this->port}/{$this->tube}";
    }
}
