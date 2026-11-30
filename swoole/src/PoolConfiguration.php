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
 * 为不依赖 Swoole 协程的运行环境提供默认连接池配置.
 *
 * FrankenPHP、php-fpm 等环境没有 Swoole 协程，使用 SingleConnectionPool
 * 复用单个连接即可，避免 HttpClientConfiguration 因缺少 PoolFactory 而失败。
 */
#[Configuration]
class PoolConfiguration implements DefinitionConfiguration
{
    public function getDefinitions(): array
    {
        return [
            PoolFactoryInterface::class => factory(static fn (): PoolFactoryInterface => new PoolFactory(false)),
        ];
    }
}
