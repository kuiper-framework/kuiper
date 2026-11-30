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

interface ServiceRegistryInterface
{
    public function getService(ServiceLocatorInterface $locator): ?object;

    public function register(string $serviceName, object $serviceInstance): void;

    /**
     * 按完整 ServiceLocator（name + namespace + version）注册服务.
     */
    public function registerService(ServiceLocatorInterface $locator, object $serviceInstance): void;

    public function deregister(string $serviceName): void;

    /**
     * @return array<string, object> all registered services indexed by service name
     */
    public function getServices(): array;
}
