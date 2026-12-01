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

namespace kuiper\rpc\client\middleware;

use kuiper\rpc\exception\ResolveAddressFailedException;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\message\ServiceLocatorInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;
use kuiper\rpc\servicediscovery\loadbalance\LoadBalanceAlgorithm;
use kuiper\rpc\servicediscovery\loadbalance\LoadBalanceInterface;
use kuiper\rpc\servicediscovery\ServiceCacheKey;
use kuiper\rpc\servicediscovery\ServiceEndpoint;
use kuiper\rpc\servicediscovery\ServiceResolverInterface;
use kuiper\rpc\transporter\Endpoint;
use Psr\SimpleCache\CacheInterface;

class ServiceDiscovery implements MiddlewareInterface
{
    /**
     * @var array<string, array{signature: string, loadBalance: LoadBalanceInterface<Endpoint>}>
     */
    private array $loadBalanceInstances = [];

    /**
     * @param non-empty-string $loadBalance LoadBalanceAlgorithm 的枚举值（round_robin/random/equality）
     * @param int              $cacheTtl    地址表缓存有效期（秒），必须为正数，避免实例下线后无法自愈
     */
    public function __construct(
        private readonly ServiceResolverInterface $serviceResolver,
        private readonly CacheInterface $cache,
        private readonly string $loadBalance = 'round_robin',
        private readonly int $cacheTtl = 60,
    ) {
        if (null === LoadBalanceAlgorithm::tryFrom($loadBalance)) {
            throw new \InvalidArgumentException(sprintf('Unknown load balance algorithm "%s", supported: %s', $loadBalance, implode(', ', array_map(static fn (LoadBalanceAlgorithm $case): string => $case->value, LoadBalanceAlgorithm::cases()))));
        }
        if ($cacheTtl <= 0) {
            throw new \InvalidArgumentException(sprintf('Service discovery cache TTL must be positive, %d given', $cacheTtl));
        }
    }

    public function process(RpcRequestInterface $request, RpcRequestHandlerInterface $handler): RpcResponseInterface
    {
        $serviceLocator = $request->getRpcMethod()->getServiceLocator();

        try {
            $endpoint = $this->resolve($serviceLocator);
        } catch (\InvalidArgumentException $e) {
            throw new ResolveAddressFailedException($request, $e->getMessage(), $e->getCode(), $e);
        }

        return $handler->handle($request->withEndpoint($this->applyConfiguredPath($request, $endpoint)));
    }

    /**
     * 服务发现只给出 host:port，请求路径沿用客户端配置的 endpoint.
     */
    private function applyConfiguredPath(RpcRequestInterface $request, Endpoint $endpoint): Endpoint
    {
        $configuredPath = $request->getEndpoint()?->getPath();

        return null === $endpoint->getPath() && null !== $configuredPath
            ? $endpoint->withPath($configuredPath)
            : $endpoint;
    }

    private function resolve(ServiceLocatorInterface $serviceLocator): Endpoint
    {
        // (string)$locator 形如 ns:name:version，`:` 是 PSR-16 保留字符，
        // 直接当缓存键会被合规实现拒绝，统一用 ServiceCacheKey 清洗
        $key = ServiceCacheKey::build($serviceLocator);

        // 尝试从缓存获取
        $cached = $this->cache->get($key);
        if ($cached instanceof ServiceEndpoint) {
            $endpoints = $cached->getEndpoints();
        } else {
            // 从服务发现解析
            $serviceEndpoint = $this->serviceResolver->resolve($serviceLocator);
            if (null === $serviceEndpoint || $serviceEndpoint->isEmpty()) {
                throw new \InvalidArgumentException("Cannot resolve service $key");
            }
            $endpoints = $serviceEndpoint->getEndpoints();
            // 不传 TTL 的地址表永不过期，实例下线后无法自愈
            $this->cache->set($key, $serviceEndpoint, $this->cacheTtl);
        }

        if (empty($endpoints)) {
            throw new \InvalidArgumentException("No endpoints available for $key");
        }

        // 负载均衡选择
        $validEndpoints = [];
        foreach ($endpoints as $endpoint) {
            if ($endpoint instanceof Endpoint) {
                $validEndpoints[] = $endpoint;
            }
        }

        return $this->selectEndpoint($validEndpoints, $key);
    }

    /**
     * 负载均衡选择（复用 servicediscovery/loadbalance 包的算法实现）.
     *
     * 按 locator 缓存负载均衡器实例以维持轮询状态；地址列表变化时重建
     * （原内联实现用 $index % count 自适应列表长度，重建后计数重新开始）.
     *
     * @param Endpoint[] $endpoints
     */
    private function selectEndpoint(array $endpoints, string $locatorKey): Endpoint
    {
        $signature = implode('|', array_map('strval', $endpoints));
        $entry = $this->loadBalanceInstances[$locatorKey] ?? null;
        if (null === $entry || $entry['signature'] !== $signature) {
            $entry = [
                'signature' => $signature,
                'loadBalance' => LoadBalanceAlgorithm::from($this->loadBalance)->create(array_values($endpoints)),
            ];
            $this->loadBalanceInstances[$locatorKey] = $entry;
        }

        $selected = $entry['loadBalance']->select();
        if (!$selected instanceof Endpoint) {
            throw new \InvalidArgumentException("No endpoints available for $locatorKey");
        }

        return $selected;
    }
}
