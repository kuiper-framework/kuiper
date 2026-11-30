<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server;

use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\server\ServiceRegistry;
use kuiper\rpc\server\ServiceRegistryInterface;
use PHPUnit\Framework\TestCase;

class ServiceRegistryTest extends TestCase
{
    private ServiceRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new ServiceRegistry();
    }

    public function testRegisterAndGetService(): void
    {
        $service = new class {
            public function hello(): string
            {
                return 'world';
            }
        };

        $this->registry->register('TestService', $service);

        $locator = new ServiceLocatorImpl('TestService', 'default', '1.0');
        $found = $this->registry->getService($locator);

        $this->assertSame($service, $found);
    }

    public function testGetServiceReturnsNullWhenNotFound(): void
    {
        $locator = new ServiceLocatorImpl('NonExistent', 'default', '1.0');
        $found = $this->registry->getService($locator);

        $this->assertNull($found);
    }

    public function testDeregisterService(): void
    {
        $service = new class {
            public function hello(): void
            {
            }
        };

        $this->registry->register('TestService', $service);
        $this->registry->deregister('TestService');

        $locator = new ServiceLocatorImpl('TestService', 'default', '1.0');
        $found = $this->registry->getService($locator);

        $this->assertNull($found);
    }

    public function testRegisterOverwritesExisting(): void
    {
        $service1 = new class {
            public function version(): string
            {
                return 'v1';
            }
        };
        $service2 = new class {
            public function version(): string
            {
                return 'v2';
            }
        };

        $this->registry->register('TestService', $service1);
        $this->registry->register('TestService', $service2);

        $locator = new ServiceLocatorImpl('TestService', 'default', '1.0');
        $found = $this->registry->getService($locator);

        $this->assertSame($service2, $found);
    }
}
