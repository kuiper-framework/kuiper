<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

use Psr\Container\ContainerInterface;

/**
 * 文档示例 ServiceA 类 - 延迟注入.
 */
class ServiceA
{
    public function __construct(
        private readonly ContainerInterface $container
    ) {
    }

    public function getB(): ServiceB
    {
        return $this->container->get(ServiceB::class);
    }
}
