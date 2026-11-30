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
 * 等权重轮询：按候选顺序循环选择，各候选被选中的频次一致.
 *
 * 与带权重的 {@see RoundRobin} 不同，本实现不考虑任何权重配置.
 *
 * @template T
 *
 * @implements LoadBalanceInterface<T>
 */
class Equality implements LoadBalanceInterface
{
    private int $index = 0;

    /**
     * @var list<T>
     */
    private readonly array $hosts;

    /**
     * @param list<T> $hosts
     */
    public function __construct(array $hosts)
    {
        $this->hosts = array_values($hosts);
    }

    /**
     * {@inheritdoc}
     *
     * @return T|null
     */
    public function select(): mixed
    {
        $count = count($this->hosts);
        if (0 === $count) {
            return null;
        }

        $host = $this->hosts[$this->index % $count];
        $this->index = ($this->index + 1) % $count;

        return $host;
    }
}
