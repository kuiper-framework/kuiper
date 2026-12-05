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

namespace kuiper\task\beanstalk;

/**
 * 普通异常（非 RetryException）的失败重试策略（自 job-queue FailStrategy
 * RETRY 平移，beanstalkd 驱动可选行为——默认 off 保持 bury 现状）.
 *
 * RETRY 语义：处理失败时按 beanstalkd 原生 releases 计数判定 release
 * （指数退避）或 bury——适合临时性故障（密钥过期、下游瞬断）场景，
 * 保证任务至少运行一次；releases 超过 maxRetries 后 bury（毒任务兜底）.
 *
 * 退避：base 秒起按 2^n 指数递增（n = 已 release 次数，封顶 8 次位移），
 * 上限 cap 秒（job-queue 生产默认 15s 起、1h 封顶）.
 */
final class FailRetry
{
    public function __construct(
        /**
         * 最大额外重试次数（releases 计数超过它才 bury）.
         */
        public readonly int $maxRetries = 5,
        /**
         * 退避基数秒（首次失败后 base × 2⁰ 秒重投）.
         */
        public readonly int $base = 15,
        /**
         * 退避上限秒.
         */
        public readonly int $cap = 3600,
    ) {
    }

    /**
     * 退避延迟：base 秒起指数递增（位移封顶 8 次防溢出）.
     */
    public function backoffDelay(int $retries): int
    {
        $delay = $this->base * (1 << min($retries, 8));

        return min($delay, $this->cap);
    }
}
