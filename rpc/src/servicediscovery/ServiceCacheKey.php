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
 * 服务地址缓存的 PSR-16 键生成.
 *
 * 服务定位器字符串形如 `ns:name:version`，`:` 属于 PSR-16 保留字符
 * （`{}()/\@:`），合规的缓存实现必须抛 InvalidArgumentException，
 * 这里统一清洗为 `-`.
 */
final class ServiceCacheKey
{
    private const KEY_PREFIX = 'kuiper.servicediscovery.';

    /**
     * PSR-16 只允许字母、数字、下划线和点，其余字符统一替换成 `-`.
     */
    public static function build(ServiceLocatorInterface $serviceLocator): string
    {
        return self::KEY_PREFIX.preg_replace('/[^A-Za-z0-9_.]/', '-', (string) $serviceLocator);
    }
}
