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

namespace kuiper\rpc\servicediscovery\loadbalance;

/**
 * 平滑加权轮询（nginx smooth weighted round-robin 算法）.
 *
 * 每次选择时给每个候选累加自身权重，选中当前权重最大的候选后，再把它的当前权重
 * 减去所有候选权重之和。这样长周期内各候选被选中的次数严格与权重成比例，
 * 且相邻两次选择不会都落在高权重候选上.
 *
 * @template T
 *
 * @implements LoadBalanceInterface<T>
 */
class RoundRobin implements LoadBalanceInterface
{
    public const DEFAULT_WEIGHT = 100;

    /**
     * @var list<T>
     */
    private readonly array $hosts;

    /**
     * @var array<int, int>
     */
    private readonly array $weights;

    /**
     * @var array<int, int>
     */
    private array $currentWeights = [];

    /**
     * @var array<int, int>
     */
    private array $selectedCounts = [];

    /**
     * @param list<T>         $hosts   候选列表，不能为空
     * @param array<int, int> $weights 与 $hosts 下标对应的权重，未提供的下标使用
     *                                 {@see RoundRobin::DEFAULT_WEIGHT}
     *
     * @throws \InvalidArgumentException 候选列表为空，或权重小于 0
     */
    public function __construct(array $hosts, array $weights = [])
    {
        $hosts = array_values($hosts);
        if ([] === $hosts) {
            throw new \InvalidArgumentException('RoundRobin hosts should not be empty');
        }
        foreach ($weights as $weight) {
            if ($weight < 0) {
                throw new \InvalidArgumentException('RoundRobin weight should not be negative');
            }
        }
        $this->hosts = $hosts;
        foreach ($this->hosts as $index => $host) {
            $weights[$index] = $weights[$index] ?? self::DEFAULT_WEIGHT;
        }
        $this->weights = $weights;
        foreach ($this->hosts as $index => $host) {
            $this->currentWeights[$index] = 0;
            $this->selectedCounts[$index] = 0;
        }
    }

    /**
     * {@inheritdoc}
     *
     * @return T|null
     */
    public function select(): mixed
    {
        $total = 0;
        $best = 0;
        foreach ($this->hosts as $index => $host) {
            $weight = $this->weights[$index];
            $this->currentWeights[$index] += $weight;
            $total += $weight;

            // 严格小于保证权重相同时先选靠前的候选
            if ($this->currentWeights[$best] < $this->currentWeights[$index]) {
                $best = $index;
            }
        }
        $this->currentWeights[$best] -= $total;
        ++$this->selectedCounts[$best];

        return $this->hosts[$best];
    }

    /**
     * 返回各候选累计被选中的次数，方便观测与测试.
     *
     * @return array<int, int> 下标与候选列表一致
     */
    public function getSelectedCounts(): array
    {
        return $this->selectedCounts;
    }
}
