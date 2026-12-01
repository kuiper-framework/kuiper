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
use kuiper\swoole\pool\PoolFactory;
use kuiper\swoole\pool\PoolFactoryInterface;

/**
 * 按运行环境提供默认的连接池工厂.
 *
 * Swoole 扩展可用时使用 DefaultConnectionPool（协程下支持并发等待），
 * 否则使用 SingleConnectionPool 复用单个连接，避免
 * HttpClientConfiguration 因缺少 PoolFactory 而失败。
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
            PoolFactoryInterface::class => factory(static fn (): PoolFactoryInterface => new PoolFactory(SwooleHelper::isEnabled())),
        ];
    }
}
