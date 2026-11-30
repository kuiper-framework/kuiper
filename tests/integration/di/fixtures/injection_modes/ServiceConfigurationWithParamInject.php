<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

use DI\Attribute\Inject;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

/**
 * 文档示例 ServiceConfigurationWithParamInject 类 - 参数级注入.
 */
#[Configuration]
class ServiceConfigurationWithParamInject
{
    #[Bean('configuredService')]
    public function service(
        #[Inject('db.connection')] Connection $connection,
        #[Inject('cache.redis')] CacheInterface $cache
    ): ServiceWithDependencies {
        return new ServiceWithDependencies($connection, $cache);
    }
}
