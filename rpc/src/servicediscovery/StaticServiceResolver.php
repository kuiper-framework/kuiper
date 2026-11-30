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
use kuiper\rpc\transporter\Endpoint;

/**
 * 静态地址表解析器.
 *
 * 直接从配置里读取「服务 → 地址列表」的映射，不依赖 DNS、注册中心等外部设施，
 * 适合地址固定的场景（内网固定地址、单实例部署、本地开发）。
 *
 * 键的匹配顺序：
 *  1. ServiceLocator 的完整字符串形式 "{namespace}:{name}:{version}"；
 *  2. 服务名 "{name}"（同一服务的不同版本共用一组地址时的兜底）。
 *
 * 示例：
 *
 * ```php
 * $resolver = new StaticServiceResolver([
 *     'demo:demo.DemoService:1.0' => ['http://10.0.0.1:8080', 'http://10.0.0.2:8080'],
 *     'demo.OtherService' => ['http://10.0.0.3:8080'],
 * ]);
 * ```
 */
class StaticServiceResolver implements ServiceResolverInterface
{
    /**
     * 服务键 → 地址列表.
     *
     * @var array<string, list<Endpoint>>
     */
    private array $services = [];

    /**
     * @param array<string, string[]> $services 服务键 → 地址列表（地址形如 http://host:port）
     */
    public function __construct(array $services = [])
    {
        foreach ($services as $key => $addresses) {
            $endpoints = [];
            foreach ((array) $addresses as $address) {
                if (!is_string($address) || '' === $address) {
                    continue;
                }
                $endpoints[] = Endpoint::fromString($address);
            }
            if ([] !== $endpoints) {
                $this->services[(string) $key] = $endpoints;
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function resolve(ServiceLocatorInterface $serviceLocator): ?ServiceEndpoint
    {
        $endpoints = $this->services[(string) $serviceLocator]
            ?? $this->services[$serviceLocator->getName()]
            ?? [];

        return [] === $endpoints ? null : new ServiceEndpoint($endpoints);
    }
}
