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

namespace kuiper\rpc\servicediscovery;

use kuiper\rpc\message\ServiceLocatorInterface;

/**
 * 链式解析器：按顺序尝试多个解析器，第一个返回结果的即被采用.
 *
 * 典型用法：优先查本地静态地址表，查不到再回退到 DNS 解析.
 */
class ChainedServiceResolver implements ServiceResolverInterface
{
    /**
     * @param ServiceResolverInterface[] $resolvers 解析器列表，按优先级排列
     */
    public function __construct(private readonly array $resolvers)
    {
    }

    /**
     * {@inheritdoc}
     */
    public function resolve(ServiceLocatorInterface $serviceLocator): ?ServiceEndpoint
    {
        $serviceEndpoint = null;
        foreach ($this->resolvers as $resolver) {
            $serviceEndpoint = $resolver->resolve($serviceLocator);
            if (null !== $serviceEndpoint) {
                break;
            }
        }

        return $serviceEndpoint;
    }
}
