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
 * 任务投递选项（后端无关的统一投递语义）.
 *
 * 字段集覆盖四存储后端（file / beanstalkd / redis / db）的全部已知
 * 语义差异，随 P1 抽象冻结一次性定稿：P2/P3 只加后端不改字段。
 *
 * 各字段按 {@see QueueInterface::capabilities()} 声明的能力校验：
 * 驱动不支持的字段取默认值时静默通过，非默认值时 put() 抛
 * {@see exception\UnsupportedCapabilityException}（能力错配 fail-fast，
 * 避免应用隐式依赖某个驱动的能力）.
 */
final class PutOptions
{
    /**
     * 默认 tube 名（与 beanstalkd 的 default tube 一致）.
     */
    public const DEFAULT_TUBE = 'default';

    public function __construct(
        /**
         * 延迟投放秒数：0（默认）立即可见；>0 时任务在 delay 秒后
         * 才可被消费（beanstalkd 原生 delayed 状态 / 文件驱动的
         * availableAt 标记）.
         */
        public readonly int $delay = 0,
        /**
         * 优先级：数值越小越优先（beanstalkd 语义）；null 表示用
         * 驱动默认（beanstalkd 1024）.
         */
        public readonly ?int $priority = null,
        /**
         * 多队列隔离名；默认 `default` 是「未指定」占位——各驱动映射到
         * 自己配置的默认队列（beanstalkd 驱动映射 TASK_BEANSTALK_TUBE）；
         * 显式指定时直接使用（能力位 tube 为 false 的驱动非默认值即抛）.
         */
        public readonly string $tube = self::DEFAULT_TUBE,
        /**
         * 可见性超时秒数：任务被消费端取走后超过 ttr 秒未确认，
         * 视为消费者崩溃，任务重新可见（beanstalkd 原生 TTR）；
         * null 表示用驱动默认.
         */
        public readonly ?int $ttr = null,
        /**
         * 任务处理完成回调 function(\Swoole\Server $server, int $taskId, mixed $result)——
         * 结果回传通道，仅 swoole task worker 驱动原生支持（capability onFinish），
         * 回调由 Swoole 原生透传，在投递来源的 worker 进程内触发.
         *
         * @var callable|null
         */
        public readonly mixed $onFinish = null,
    ) {
    }
}
