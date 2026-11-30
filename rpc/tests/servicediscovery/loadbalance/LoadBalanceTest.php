<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\servicediscovery\loadbalance;

use kuiper\rpc\servicediscovery\loadbalance\Equality;
use kuiper\rpc\servicediscovery\loadbalance\LoadBalanceAlgorithm;
use kuiper\rpc\servicediscovery\loadbalance\Random;
use kuiper\rpc\servicediscovery\loadbalance\RoundRobin;
use PHPUnit\Framework\TestCase;

class LoadBalanceTest extends TestCase
{
    public function testRoundRobinCyclesWithoutWeights(): void
    {
        $lb = new RoundRobin(['a', 'b', 'c']);
        $selected = [];
        for ($i = 0; $i < 6; ++$i) {
            $selected[] = $lb->select();
        }

        // 等权重时按顺序严格轮转
        $this->assertSame(['a', 'b', 'c', 'a', 'b', 'c'], $selected);
        $this->assertSame([2, 2, 2], $lb->getSelectedCounts());
    }

    public function testRoundRobinWeightedDistribution(): void
    {
        $lb = new RoundRobin(['a', 'b'], [1, 3]);
        $selected = [];
        for ($i = 0; $i < 4; ++$i) {
            $selected[] = $lb->select();
        }

        // 平滑加权轮询：4 次选择里 a 命中 1 次、b 命中 3 次，与权重 1:3 成比例
        $this->assertSame(['b', 'a', 'b', 'b'], $selected);
        $this->assertSame([1, 3], $lb->getSelectedCounts());
    }

    public function testRoundRobinLongRunDistribution(): void
    {
        $lb = new RoundRobin(['a', 'b', 'c'], [1, 2, 1]);
        for ($i = 0; $i < 400; ++$i) {
            $lb->select();
        }

        // 长周期内次数与权重严格成比例（共 400 次：a 100、b 200、c 100）
        $this->assertSame([100, 200, 100], $lb->getSelectedCounts());
    }

    public function testRoundRobinUsesDefaultWeightForMissingKeys(): void
    {
        $lb = new RoundRobin(['a', 'b']);
        for ($i = 0; $i < 100; ++$i) {
            $lb->select();
        }

        // 未配置权重时全部按 DEFAULT_WEIGHT 轮转
        $this->assertSame([50, 50], $lb->getSelectedCounts());
    }

    public function testRoundRobinRejectsEmptyHosts(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RoundRobin([]);
    }

    public function testRoundRobinRejectsNegativeWeight(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RoundRobin(['a', 'b'], [1, -2]);
    }

    public function testRandomReturnsCandidateFromList(): void
    {
        $lb = new Random(['a', 'b', 'c']);
        $seen = [];
        for ($i = 0; $i < 200; ++$i) {
            $value = $lb->select();
            $this->assertNotNull($value);
            $seen[$value] = true;
        }

        $keys = array_keys($seen);
        sort($keys);
        $this->assertSame(['a', 'b', 'c'], $keys);
    }

    public function testRandomReturnsNullWithoutCandidates(): void
    {
        $this->assertNull((new Random([]))->select());
    }

    public function testEqualityCyclesInOrder(): void
    {
        $lb = new Equality(['a', 'b']);
        $selected = [];
        for ($i = 0; $i < 5; ++$i) {
            $selected[] = $lb->select();
        }

        $this->assertSame(['a', 'b', 'a', 'b', 'a'], $selected);
    }

    public function testEqualityReturnsNullWithoutCandidates(): void
    {
        $this->assertNull((new Equality([]))->select());
    }

    public function testEnumValuesMatchMiddlewareConfigStrings(): void
    {
        $this->assertSame('round_robin', LoadBalanceAlgorithm::ROUND_ROBIN->value);
        $this->assertSame('random', LoadBalanceAlgorithm::RANDOM->value);
        $this->assertSame('equality', LoadBalanceAlgorithm::EQUALITY->value);
    }

    public function testCreateBuildsMatchingAlgorithm(): void
    {
        $hosts = ['a', 'b'];

        $this->assertInstanceOf(RoundRobin::class, LoadBalanceAlgorithm::ROUND_ROBIN->create($hosts));
        $this->assertInstanceOf(Random::class, LoadBalanceAlgorithm::RANDOM->create($hosts));
        $this->assertInstanceOf(Equality::class, LoadBalanceAlgorithm::EQUALITY->create($hosts));
    }
}
