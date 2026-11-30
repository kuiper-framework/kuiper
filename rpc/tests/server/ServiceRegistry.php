<?php

declare(strict_types=1);

namespace kuiper\rpc\server;

use kuiper\rpc\message\ServiceLocatorInterface;

/**
 * Simple in-memory service registry implementation.
 */
class ServiceRegistry implements ServiceRegistryInterface
{
    /**
     * @var object[]
     */
    private array $services = [];

    public function getService(ServiceLocatorInterface $locator): ?object
    {
        return $this->services[$locator->getName()] ?? null;
    }

    public function register(string $serviceName, object $serviceInstance): void
    {
        $this->services[$serviceName] = $serviceInstance;
    }

    public function registerService(ServiceLocatorInterface $locator, object $serviceInstance): void
    {
        $this->services[$locator->getName()] = $serviceInstance;
    }

    public function deregister(string $serviceName): void
    {
        unset($this->services[$serviceName]);
    }

    public function getServices(): array
    {
        return $this->services;
    }
}
