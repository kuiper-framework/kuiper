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

namespace kuiper\task\beanstalk;

/**
 * 消费端端点来源：可周期重新解析，用于实例扩缩容与 IP 变化后的自愈.
 *
 * 静态端点配置直接给 {@see \kuiper\task\BeanstalkQueue} 的端点数组；
 * SRV 等动态来源实现本接口，由消费编排组件（task-worker-pool）按
 * 周期 diff 槽位（见 consumer/SlotPlanner）.
 */
interface EndpointResolverInterface
{
    /**
     * @return array<int, array{host: string, port: int}> 索引连续的端点列表
     */
    public function resolve(): array;
}
