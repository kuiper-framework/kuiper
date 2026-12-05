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

use PHPUnit\Framework\TestCase;

class SlotPlannerTest extends TestCase
{
    private const TUBES = [['tube' => 'default', 'concurrency' => 2], ['tube' => 'important', 'concurrency' => 1]];

    public function testPlanStartsAllEndpointTubeCombinations(): void
    {
        $endpoints = [
            ['host' => '10.0.0.1', 'port' => 11300],
            ['host' => '10.0.0.2', 'port' => 11300],
        ];

        $plan = SlotPlanner::plan([], $endpoints, self::TUBES);

        self::assertSame([], $plan['stop']);
        $started = array_map(static fn (array $d): string => $d['tube'].'@'.$d['host'].':'.$d['port'], $plan['start']);
        self::assertSame([
            'default@10.0.0.1:11300', 'default@10.0.0.2:11300', // default 并发 2
            'default@10.0.0.1:11300', 'default@10.0.0.2:11300',
            'important@10.0.0.1:11300', 'important@10.0.0.2:11300',
        ], $started, '槽位 = tube 展开 × 端点集合');
    }

    public function testPlanStopsWorkersOnRemovedEndpoints(): void
    {
        $current = [
            new WorkerSlot(0, 'default', '10.0.0.1', 11300),
            new WorkerSlot(1, 'default', '10.0.0.9', 11300), // 端点已消失
        ];

        $plan = SlotPlanner::plan($current, [['host' => '10.0.0.1', 'port' => 11300]], [['tube' => 'default', 'concurrency' => 1]]);

        self::assertSame([1], array_map(static fn (WorkerSlot $slot): int => $slot->workerId, $plan['stop']));
        self::assertSame([], $plan['start'], '存活的槽位不重启');
    }

    public function testPlanIgnoresEndpointOrderShuffle(): void
    {
        $endpoints = [
            ['host' => '10.0.0.1', 'port' => 11300],
            ['host' => '10.0.0.2', 'port' => 11300],
        ];
        $current = [
            new WorkerSlot(0, 'default', '10.0.0.1', 11300),
            new WorkerSlot(1, 'default', '10.0.0.2', 11300),
        ];

        $shuffled = array_reverse($endpoints);
        $plan = SlotPlanner::plan($current, $shuffled, [['tube' => 'default', 'concurrency' => 1]]);

        self::assertSame([], $plan['stop'], '端点顺序抖动不触发重启');
        self::assertSame([], $plan['start']);
    }

    public function testPlanKeepsCurrentSlotsOnEmptyResolution(): void
    {
        // DNS 抖动保护：空解析结果不变更（避免全量重启）
        $current = [new WorkerSlot(0, 'default', '10.0.0.1', 11300)];

        $plan = SlotPlanner::plan($current, [], self::TUBES);

        self::assertSame([], $plan['stop']);
        self::assertSame([], $plan['start']);
    }

    public function testPlanStartsWorkersForScaledUpEndpoint(): void
    {
        $current = [new WorkerSlot(0, 'default', '10.0.0.1', 11300)];

        $plan = SlotPlanner::plan($current, [
            ['host' => '10.0.0.1', 'port' => 11300],
            ['host' => '10.0.0.3', 'port' => 11300], // 扩容新实例
        ], [['tube' => 'default', 'concurrency' => 1]]);

        self::assertSame([], $plan['stop']);
        self::assertSame([['tube' => 'default', 'host' => '10.0.0.3', 'port' => 11300]], $plan['start'], '扩容补位');
    }

    public function testPlanRespectsConcurrencyWithoutDuplicates(): void
    {
        // 同一端点并发 3：已跑 1 个，再补 2 个（不是 3 个）
        $endpoints = [['host' => '10.0.0.1', 'port' => 11300]];
        $current = [new WorkerSlot(0, 'default', '10.0.0.1', 11300)];

        $plan = SlotPlanner::plan($current, $endpoints, [['tube' => 'default', 'concurrency' => 3]]);

        self::assertSame([], $plan['stop']);
        self::assertCount(2, $plan['start'], '并发 3 已跑 1 个只补 2 个');
    }
}
