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
 * 负载均衡算法枚举.
 *
 * 枚举值与 `ServiceDiscovery` 中间件配置的 `load_balance` 字符串一致.
 */
enum LoadBalanceAlgorithm: string
{
    case ROUND_ROBIN = 'round_robin';

    case RANDOM = 'random';

    case EQUALITY = 'equality';

    /**
     * 按算法创建负载均衡器.
     *
     * @template T
     *
     * @param list<T>         $hosts   候选列表
     * @param array<int, int> $weights 与 $hosts 下标对应的权重，仅 round_robin 使用，
     *                                 未提供的下标默认权重 100
     *
     * @return LoadBalanceInterface<T>
     */
    public function create(array $hosts, array $weights = []): LoadBalanceInterface
    {
        return match ($this) {
            self::ROUND_ROBIN => new RoundRobin($hosts, $weights),
            self::RANDOM => new Random($hosts),
            self::EQUALITY => new Equality($hosts),
        };
    }
}
