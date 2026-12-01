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

namespace kuiper\swoole;

use function DI\factory;

use kuiper\di\attribute\Configuration;
use kuiper\di\DefinitionConfiguration;
use kuiper\swoole\coroutine\Coroutine;
use kuiper\swoole\pool\PoolFactory;
use kuiper\swoole\pool\PoolFactoryInterface;

/**
 * 按运行环境提供默认的连接池工厂.
 *
 * 装配判据必须与池实现的判据一致：DefaultConnectionPool 的通道实现按
 * Coroutine::isEnabled() 选择（协程环境用 Swoole Channel，否则退化为
 * SplQueueChannel 忙等）。这里若按 extension_loaded('swoole') 判断，
 * 装了扩展的非协程 FPM 会拿到 DefaultConnectionPool，内部退化为
 * SplQueueChannel 忙等（usleep 10ms 到 wait_timeout 3s）阻塞 worker。
 * 统一以运行环境（当前是否处于协程）为准。
 *
 * 原实现无条件传入 coroutineEnabled=false，导致即使 Swoole 服务内
 * 也只会拿到 SingleConnectionPool，DefaultConnectionPool 永远不会被 DI 使用。
 */
#[Configuration]
class PoolConfiguration implements DefinitionConfiguration
{
    public function getDefinitions(): array
    {
        return [
            PoolFactoryInterface::class => factory(static fn (): PoolFactoryInterface => new PoolFactory(Coroutine::isEnabled())),
        ];
    }
}
