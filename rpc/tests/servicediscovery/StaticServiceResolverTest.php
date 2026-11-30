<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\servicediscovery;

use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\servicediscovery\StaticServiceResolver;
use kuiper\rpc\transporter\Endpoint;
use PHPUnit\Framework\TestCase;

class StaticServiceResolverTest extends TestCase
{
    public function testResolveByFullLocatorKey(): void
    {
        $resolver = new StaticServiceResolver([
            'demo:demo.DemoService:1.0' => ['http://10.0.0.1:8080', 'http://10.0.0.2:8080'],
        ]);

        $serviceEndpoint = $resolver->resolve(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'));

        $this->assertNotNull($serviceEndpoint);
        $endpoints = $serviceEndpoint->getEndpoints();
        $this->assertCount(2, $endpoints);
        $first = $endpoints[0] ?? null;
        $this->assertInstanceOf(Endpoint::class, $first);
        $this->assertSame('10.0.0.1:8080', $first->getAddress());
    }

    public function testResolveFallsBackToServiceName(): void
    {
        $resolver = new StaticServiceResolver([
            'demo.OtherService' => ['http://10.0.0.3:8080'],
        ]);

        $serviceEndpoint = $resolver->resolve(new ServiceLocatorImpl('demo.OtherService', 'demo', '1.0'));

        $this->assertNotNull($serviceEndpoint);
        $endpoints = $serviceEndpoint->getEndpoints();
        $this->assertCount(1, $endpoints);
        $first = $endpoints[0] ?? null;
        $this->assertInstanceOf(Endpoint::class, $first);
        $this->assertSame('10.0.0.3:8080', $first->getAddress());
    }

    public function testResolveReturnsNullWhenServiceIsUnknown(): void
    {
        $resolver = new StaticServiceResolver([
            'demo.DemoService' => ['http://10.0.0.1:8080'],
        ]);

        $this->assertNull($resolver->resolve(new ServiceLocatorImpl('demo.Unknown', 'demo', '1.0')));
    }

    public function testInvalidAddressesAreIgnored(): void
    {
        $resolver = new StaticServiceResolver([
            'demo.DemoService' => ['', 'http://10.0.0.1:8080'],
        ]);

        $serviceEndpoint = $resolver->resolve(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'));

        $this->assertNotNull($serviceEndpoint);
        $this->assertCount(1, $serviceEndpoint->getEndpoints());
    }
}
