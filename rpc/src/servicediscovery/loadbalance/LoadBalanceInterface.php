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
 * 负载均衡接口.
 *
 * 实现类在构造时持有候选列表（通常是 {@see \kuiper\rpc\transporter\Endpoint} 列表），
 * 每次 {@see LoadBalanceInterface::select()} 按各自的算法返回下一个候选.
 *
 * @template T 候选元素类型
 */
interface LoadBalanceInterface
{
    /**
     * 选择下一个候选.
     *
     * @return T|null 候选列表为空时返回 null
     */
    public function select(): mixed;
}
