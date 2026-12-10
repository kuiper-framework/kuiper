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

namespace kuiper\task\e2e;

/**
 * e2e 子进程的有界清理：SIGTERM → 有界等待 → 超时升级 SIGKILL → proc_close.
 *
 * proc_close() 会阻塞到子进程真正退出——子进程不响应 SIGTERM 时（CI 慢机上
 * 消费池 drain 超时、信号尚未送达、进程僵死），它就是无限等待，整个 phpunit
 * 随之挂住：CI 上表现为 unit 步骤长时间 in_progress 且无新输出（GitHub
 * Actions 对 in_progress job 不提供实时日志，事后只能看到「步骤未结束」）。
 * 这里的等待有上限，超时即 SIGKILL，保证测试进程一定能收尾。
 */
final class TaskE2eProcess
{
    /**
     * SIGTERM 后等待子进程退出的上限（秒）.
     */
    private const TERM_TIMEOUT = 5.0;

    /**
     * 轮询间隔（微秒）.
     */
    private const POLL_INTERVAL = 100_000;

    /**
     * 停止并回收子进程（已退出则直接回收）.
     *
     * @param resource $proc proc_open 返回的进程资源
     */
    public static function stop(mixed $proc): void
    {
        if (!\is_resource($proc)) {
            return;
        }
        if (!self::isRunning($proc)) {
            @proc_close($proc);

            return;
        }
        self::signal($proc, 'SIGTERM', 15);
        $deadline = microtime(true) + self::TERM_TIMEOUT;
        while (microtime(true) < $deadline) {
            if (!self::isRunning($proc)) {
                break;
            }
            usleep(self::POLL_INTERVAL);
        }
        if (self::isRunning($proc)) {
            // 不响应 SIGTERM：升级 SIGKILL，保证子进程一定消失（否则 proc_close 无限等）
            self::signal($proc, 'SIGKILL', 9);
        }
        @proc_close($proc);
    }

    private static function isRunning(mixed $proc): bool
    {
        $status = proc_get_status($proc);

        return (bool) ($status['running'] ?? false);
    }

    /**
     * 发信号（常量按需回退到字面量：ext-pcntl 未加载时 SIGTERM 常量不可用）.
     */
    private static function signal(mixed $proc, string $constant, int $fallback): void
    {
        $signal = \defined($constant) ? \constant($constant) : $fallback;
        if (\is_int($signal)) {
            proc_terminate($proc, $signal);
        }
    }
}
