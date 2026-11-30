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
use Psr\SimpleCache\CacheInterface;

/**
 * 带缓存的解析器：包装另一个解析器，用 PSR-16 缓存解析结果.
 *
 * 缓存值是 {@see ServiceEndpoint} 对象（与 `ServiceDiscovery` 中间件的缓存行为一致），
 * 需要缓存后端支持对象序列化（项目内置的 stash/Ephemeral/Redis 驱动均支持）.
 * 解析失败（null）的结果也会被缓存，避免反复查询不可用的服务.
 *
 * 缓存键基于服务定位器字符串生成，已做 PSR-16 键字符约束的清洗.
 */
class CachedServiceResolver implements ServiceResolverInterface
{
    private const CACHE_MISS = "\0kuiper.servicediscovery.miss";

    private const KEY_PREFIX = 'kuiper.servicediscovery.';

    /**
     * @param ServiceResolverInterface $resolver 被包装的解析器
     * @param CacheInterface           $cache    PSR-16 缓存
     * @param int|null                 $ttl      缓存有效期（秒），null 时使用缓存后端的默认 TTL
     */
    public function __construct(
        private readonly ServiceResolverInterface $resolver,
        private readonly CacheInterface $cache,
        private readonly ?int $ttl = null,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function resolve(ServiceLocatorInterface $serviceLocator): ?ServiceEndpoint
    {
        $key = $this->buildCacheKey($serviceLocator);
        $cached = $this->cache->get($key, self::CACHE_MISS);
        if (self::CACHE_MISS !== $cached) {
            return $cached instanceof ServiceEndpoint ? $cached : null;
        }

        $endpoint = $this->resolver->resolve($serviceLocator);
        $this->cache->set($key, $endpoint, $this->ttl);

        return $endpoint;
    }

    /**
     * 清理指定服务的缓存，下次解析会重新查询.
     */
    public function invalidate(ServiceLocatorInterface $serviceLocator): void
    {
        $this->cache->delete($this->buildCacheKey($serviceLocator));
    }

    /**
     * PSR-16 只允许字母、数字、下划线和点，其余字符统一替换成 `-`.
     */
    private function buildCacheKey(ServiceLocatorInterface $serviceLocator): string
    {
        return self::KEY_PREFIX.preg_replace('/[^A-Za-z0-9_.]/', '-', (string) $serviceLocator);
    }
}
