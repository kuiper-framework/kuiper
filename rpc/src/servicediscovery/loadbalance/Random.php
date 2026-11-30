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
 * 随机选择候选.
 *
 * @template T
 *
 * @implements LoadBalanceInterface<T>
 */
class Random implements LoadBalanceInterface
{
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
        if ([] === $this->hosts) {
            return null;
        }

        return $this->hosts[random_int(0, count($this->hosts) - 1)];
    }
}
