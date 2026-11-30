<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server;

use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\server\InMemoryServiceRegistry;
use PHPUnit\Framework\TestCase;

class InMemoryServiceRegistryTest extends TestCase
{
    public function testRegisterLookupAndDeregister(): void
    {
        $registry = new InMemoryServiceRegistry();
        $service = new \stdClass();

        $registry->register('demo.DemoService', $service);

        $locator = new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0');
        $this->assertSame($service, $registry->getService($locator));

        $registry->deregister('demo.DemoService');
        $this->assertNull($registry->getService($locator));
    }

    public function testRegisterOverwritesExistingService(): void
    {
        $registry = new InMemoryServiceRegistry();
        $first = new \stdClass();
        $second = new \stdClass();

        $registry->register('demo.DemoService', $first);
        $registry->register('demo.DemoService', $second);

        $locator = new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0');
        $this->assertSame($second, $registry->getService($locator));
    }

    public function testVersionedRegistrationUsesExactLocatorAndNameFallback(): void
    {
        $registry = new InMemoryServiceRegistry();
        $v1 = new \stdClass();
        $v2 = new \stdClass();

        $registry->registerService(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'), $v1);
        $registry->registerService(new ServiceLocatorImpl('demo.DemoService', 'demo', '2.0'), $v2);

        $this->assertSame($v1, $registry->getService(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0')));
        $this->assertSame($v2, $registry->getService(new ServiceLocatorImpl('demo.DemoService', 'demo', '2.0')));
        // Name-only locator falls back to the last registered service
        $this->assertSame($v2, $registry->getService(new ServiceLocatorImpl('demo.DemoService', '', '1.0')));
        $this->assertSame(['demo.DemoService' => $v2], $registry->getServices());
    }

    public function testGetServicesDeduplicatesAliases(): void
    {
        $registry = new InMemoryServiceRegistry();
        $service = new \stdClass();
        $registry->register('IpObj', $service);
        $registry->register('winwin.ip.IpObj', $service);

        $this->assertSame(['IpObj' => $service], $registry->getServices());
    }

    public function testDeregisterRemovesNameAndVersionedEntries(): void
    {
        $registry = new InMemoryServiceRegistry();
        $service = new \stdClass();
        $registry->registerService(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'), $service);

        $registry->deregister('demo.DemoService');

        $this->assertNull($registry->getService(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0')));
        $this->assertSame([], $registry->getServices());
    }
}
