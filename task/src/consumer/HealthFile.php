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
 * 健康状态文件（消费编排组件专用，自 job-queue 生产实践平移）：
 * worker 每次成功消费循环后刷新，master 周期检查 staleness.
 *
 * 全部 worker 长时间无法从任何实例消费到任务时，master 主动退出触发
 * 容器重启（k8s 重建 Pod 并重新解析 SRV），避免「进程存活但完全失去
 * 消费能力」的静默故障.
 */
final class HealthFile
{
    /**
     * staleness 上限（秒）：超过该时长没有任何 worker 成功消费即判定
     * 不健康。消费循环每次调用都是一次「reserve 成功或干净超时」——
     * 正常情况下 staleness 恒小于 2 秒；上限要容忍队列空闲期（无任务
     * 可取不算失败）以及短暂网络抖动.
     */
    public const STALENESS_LIMIT = 120;

    /**
     * 原子写：先写临时文件再 rename，避免探针/检查读到半截内容.
     */
    public static function touch(string $path, int $workerId): void
    {
        $tmp = $path.'.'.getmypid().'.tmp';
        if (false === @file_put_contents($tmp, (string) time().'|'.$workerId)) {
            return;
        }
        @rename($tmp, $path);
    }

    /**
     * @return int|null 文件 mtime（时间戳），文件不存在或不可读返回 null
     */
    public static function lastTouch(string $path): ?int
    {
        $mtime = @filemtime($path);

        return false === $mtime ? null : $mtime;
    }

    public static function isStale(string $path, int $now, int $limit = self::STALENESS_LIMIT): bool
    {
        $last = self::lastTouch($path);

        return null === $last || $now - $last > $limit;
    }
}
