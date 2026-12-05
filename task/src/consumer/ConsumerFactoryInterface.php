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

use kuiper\task\ConsumerInterface;

/**
 * 消费编排组件的驱动实例工厂：每槽位在 fork 后构造独立的
 * {@see ConsumerInterface} 实现.
 *
 * 连接与缓存类资源不能跨 pcntl_fork 继承（fd 在父子进程共享会交叉
 * 读写），工厂只在 worker 子进程内被调用。beanstalkd 驱动的默认实现
 * 由 TaskPoolConfiguration 注册（构造完整 BeanstalkQueue：容器引用、
 * 处理器注册表、埋点与失败策略）.
 */
interface ConsumerFactoryInterface
{
    public function create(string $tube, string $host, int $port): ConsumerInterface;
}
