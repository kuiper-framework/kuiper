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

namespace kuiper\rpc\server;

use kuiper\rpc\message\ServiceLocatorInterface;

/**
 * 基于内存数组的服务注册表实现.
 *
 * - register() 只按服务名注册，兼容只使用 name 路由的场景
 * - registerService() 额外保存 name + namespace + version，可精确匹配多版本
 * - getService() 优先精确匹配，找不到时回退到 name
 */
final class InMemoryServiceRegistry implements ServiceRegistryInterface
{
    /**
     * @var array<string, object>
     */
    private array $services = [];

    /**
     * @var array<string, array{locator: ServiceLocatorInterface, service: object}>
     */
    private array $versionedServices = [];

    public function getService(ServiceLocatorInterface $locator): ?object
    {
        $key = (string) $locator;
        if (isset($this->versionedServices[$key])) {
            return $this->versionedServices[$key]['service'];
        }

        return $this->services[$locator->getName()] ?? null;
    }

    public function register(string $serviceName, object $serviceInstance): void
    {
        $this->services[$serviceName] = $serviceInstance;
    }

    public function registerService(ServiceLocatorInterface $locator, object $serviceInstance): void
    {
        $this->versionedServices[(string) $locator] = [
            'locator' => $locator,
            'service' => $serviceInstance,
        ];
        $this->services[$locator->getName()] = $serviceInstance;
    }

    public function deregister(string $serviceName): void
    {
        unset($this->services[$serviceName]);
        foreach ($this->versionedServices as $key => $entry) {
            if ($entry['locator']->getName() === $serviceName) {
                unset($this->versionedServices[$key]);
            }
        }
    }

    /**
     * @return array<string, object>
     */
    public function getServices(): array
    {
        $services = [];
        $seen = [];
        foreach ($this->services as $name => $service) {
            $objectId = spl_object_id($service);
            if (isset($seen[$objectId])) {
                continue;
            }
            $seen[$objectId] = true;
            $services[$name] = $service;
        }

        return $services;
    }
}
