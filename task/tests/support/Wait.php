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

namespace kuiper\task\support;

/**
 * 测试侧的有界等待原语：条件轮询 + 子进程回收。
 *
 * CI 慢机形态下（GitHub Actions 2 核 runner：phpunit 与 mysql /
 * redis / beanstalkd 容器抢同一对核），任何「无 deadline 的等待」都会
 * 把整个 unit 套件拖成无限挂起——表现为 job 长时间 in_progress 且
 * 无新输出（PHPUnit 逐字符写进度，挂死前一个字符都写不出来）。
 *
 * 这里统一收敛两类无界等待：
 *  - 条件等待（等任务就绪 / 等退避到期 / 等状态翻转）：轮询到条件成立
 *    或超时为止，不依赖固定 sleep 的时序赌注；
 *  - 子进程等待（fork 出的 worker / 消费者）：WNOHANG 轮询，超时升级
 *    SIGKILL 后再回收，绝不让 pcntl_waitpid 无限阻塞。
 */
final class Wait
{
    /**
     * 轮询间隔（微秒）.
     */
    private const INTERVAL_MICROSECONDS = 50_000;

    /**
     * 有界轮询等待条件成立.
     *
     * @param callable(): bool $probe          条件探针（成立返回 true）
     * @param float            $timeoutSeconds 超时上限（秒）
     *
     * @return bool 超时前条件成立返回 true
     */
    public static function until(callable $probe, float $timeoutSeconds): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;
        while (true) {
            if ($probe()) {
                return true;
            }
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(self::INTERVAL_MICROSECONDS);
        }
    }

    /**
     * 有界等待子进程退出；超时则 SIGKILL 强制结束后再回收.
     *
     * pcntl_waitpid() 默认阻塞等待——子进程不退出时它就是无限等待，整个
     * phpunit 随之挂住。这里改用 WNOHANG 轮询 + 超时升级 SIGKILL，保证
     * 父进程一定能收尾。
     *
     * @return array{0: bool, 1: int} [是否在超时前自行退出, 子进程退出状态]
     */
    public static function childExit(int $pid, float $timeoutSeconds): array
    {
        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            $result = pcntl_waitpid($pid, $status, WNOHANG);
            if ($pid === $result) {
                return [true, $status];
            }
            if (-1 === $result) {
                // ECHILD：子进程已被回收（不存在可等待的子进程）
                return [true, -1];
            }
            usleep(self::INTERVAL_MICROSECONDS);
        }

        // 超时未退出：升级 SIGKILL——SIGKILL 必然终止进程，随后阻塞回收
        // 不再有无限等待风险
        @posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);

        return [false, $status];
    }
}
