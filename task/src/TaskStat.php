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
 * 任务状态快照：{@see QueueStatInterface::stat()} 的查询结果.
 *
 * 字段以 beanstalkd stats-job 的生命周期计数为蓝本（四端中语义
 * 最完整）；其他后端按各自语义映射同名概念，取不到的计数为 0.
 */
final class TaskStat
{
    public function __construct(
        private readonly string $id,
        /**
         * 所属队列名（beanstalkd tube；其他后端为队列键名）.
         */
        private readonly string $tube,
        /**
         * 生命周期状态：ready / delayed / reserved / buried.
         */
        private readonly string $state,
        private readonly int $priority,
        /**
         * 可见性超时秒数.
         */
        private readonly int $ttr,
        /**
         * 重试（release）次数——重试上限判断的原生计数.
         */
        private readonly int $releases = 0,
        /**
         * 被消费端取走的次数.
         */
        private readonly int $reserves = 0,
        /**
         * 可见性超时（reserve 后未确认超时释放）次数.
         */
        private readonly int $timeouts = 0,
        /**
         * 被埋葬（毒任务兜底）次数.
         */
        private readonly int $buries = 0,
        /**
         * 被人工踢回（bury 后恢复）次数.
         */
        private readonly int $kicks = 0,
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getTube(): string
    {
        return $this->tube;
    }

    /**
     * 生命周期状态：ready / delayed / reserved / buried.
     */
    public function getState(): string
    {
        return $this->state;
    }

    public function getPriority(): int
    {
        return $this->priority;
    }

    public function getTtr(): int
    {
        return $this->ttr;
    }

    public function getReleases(): int
    {
        return $this->releases;
    }

    public function getReserves(): int
    {
        return $this->reserves;
    }

    public function getTimeouts(): int
    {
        return $this->timeouts;
    }

    public function getBuries(): int
    {
        return $this->buries;
    }

    public function getKicks(): int
    {
        return $this->kicks;
    }
}
