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
 * 队列驱动能力声明.
 *
 * 抽象接口按 capability 路线设计：接口面覆盖完整投递语义
 * （{@see PutOptions} 字段集冻结到位），各驱动以能力位诚实声明
 * 当前实现——能力位为 false 时对应选项非默认值会在 put() 抛
 * {@see exception\UnsupportedCapabilityException}，应用可据此探测
 * 并写降级逻辑（`if ($queue->capabilities()->delay)`），而不是部署
 * 换端后运行期才失败.
 *
 * 能力位集随 P1 冻结（含 P2/P3 才实现的后端位）；后续演进仅限
 * 驱动内部把 false 翻为 true（行为增强、接口不变）.
 */
final class TaskCapabilities
{
    public function __construct(
        /**
         * 延迟投放（{@see PutOptions::$delay}）.
         */
        public readonly bool $delay,
        /**
         * 优先级（{@see PutOptions::$priority}）.
         */
        public readonly bool $priority,
        /**
         * 多队列隔离（{@see PutOptions::$tube}）.
         */
        public readonly bool $tube,
        /**
         * 可见性超时（{@see PutOptions::$ttr}）.
         */
        public readonly bool $ttr,
        /**
         * 任务状态查询（{@see QueueStatInterface}）.
         */
        public readonly bool $stat,
        /**
         * 结果回传（{@see PutOptions::$onFinish}）.
         */
        public readonly bool $onFinish,
    ) {
    }

    /**
     * 能力位摘要（装配期能力日志用）：如 `delay,tube,stat`.
     */
    public function describe(): string
    {
        $parts = [];
        foreach (['delay', 'priority', 'tube', 'ttr', 'stat', 'onFinish'] as $name) {
            if ($this->{$name}) {
                $parts[] = $name;
            }
        }

        return implode(',', $parts) ?: 'none';
    }
}
