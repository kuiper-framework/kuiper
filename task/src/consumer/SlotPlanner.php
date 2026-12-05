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
 * 槽位规划：对比在跑槽位与实时端点集合，得出需要停止/启动的槽位
 * （自 job-queue 平移，P12 端点自愈核心）.
 *
 * 纯函数，master 单点决策——worker 进程内不做任何端点自主决策
 * （各 worker 私有副本上的确定性选择必然趋同到同一实例）.
 *
 * 与 job-queue 原版的差异：在跑组合按数量记账（原版按「组合存在」
 * 去重，并发数上调后不会补齐差额槽位）——本版并发调整可热补位，
 * 端点顺序抖动仍不触发重启.
 */
final class SlotPlanner
{
    /**
     * @param array<int, WorkerSlot>                            $current   在跑槽位
     * @param array<int, array{host: string, port: int}>        $endpoints 实时解析结果；
     *                                                                     空数组视为 DNS 抖动，返回无变更（避免全量重启）
     * @param array<int, array{tube: string, concurrency: int}> $tubes
     *
     * @return array{stop: array<int, WorkerSlot>, start: array<int, array{tube: string, host: string, port: int}>}
     */
    public static function plan(array $current, array $endpoints, array $tubes): array
    {
        $noChange = ['stop' => [], 'start' => []];
        if ([] === $endpoints) {
            return $noChange;
        }

        $aliveKeys = [];
        foreach ($endpoints as $endpoint) {
            $aliveKeys[$endpoint['host'].':'.$endpoint['port']] = true;
        }

        $stop = [];
        foreach ($current as $slot) {
            if (!isset($aliveKeys[$slot->host.':'.$slot->port])) {
                $stop[] = $slot;
            }
        }

        // 在跑组合按数量记账（同端点同 tube 的多个 worker 各占一个名额），
        // 与期望展开（tube 并发 × 端点）按序抵消：端点顺序抖动不触发重启
        // （名额配对无关顺序），并发数上调时可补齐差额槽位
        $running = [];
        foreach ($current as $slot) {
            if (isset($aliveKeys[$slot->host.':'.$slot->port])) {
                $key = $slot->tube.'|'.$slot->host.':'.$slot->port;
                $running[$key] = ($running[$key] ?? 0) + 1;
            }
        }

        $start = [];
        foreach ($tubes as $tube) {
            for ($i = 0; $i < $tube['concurrency']; ++$i) {
                foreach ($endpoints as $endpoint) {
                    $key = $tube['tube'].'|'.$endpoint['host'].':'.$endpoint['port'];
                    if (($running[$key] ?? 0) > 0) {
                        --$running[$key];
                        continue;
                    }
                    $start[] = [
                        'tube' => $tube['tube'],
                        'host' => $endpoint['host'],
                        'port' => $endpoint['port'],
                    ];
                }
            }
        }

        return ['stop' => $stop, 'start' => $start];
    }
}
