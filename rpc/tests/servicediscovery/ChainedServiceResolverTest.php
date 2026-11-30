<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\servicediscovery;

use kuiper\rpc\message\ServiceLocatorInterface;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\servicediscovery\ChainedServiceResolver;
use kuiper\rpc\servicediscovery\ServiceEndpoint;
use kuiper\rpc\servicediscovery\ServiceResolverInterface;
use kuiper\rpc\transporter\Endpoint;
use PHPUnit\Framework\TestCase;

class ChainedServiceResolverTest extends TestCase
{
    public function testFirstResolverWins(): void
    {
        $first = new StubResolver(new Endpoint('tcp', '10.0.0.1', 8080));
        $second = new StubResolver(new Endpoint('tcp', '10.0.0.2', 8080));
        $resolver = new ChainedServiceResolver([$first, $second]);

        $serviceEndpoint = $resolver->resolve(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'));

        $this->assertNotNull($serviceEndpoint);
        $endpoint = $serviceEndpoint->getEndpoints()[0];
        $this->assertInstanceOf(Endpoint::class, $endpoint);
        $this->assertSame('10.0.0.1', $endpoint->getHost());
        // 命中第一个后不再询问后续解析器
        $this->assertSame(0, $second->calls);
    }

    public function testFallsBackToNextResolver(): void
    {
        $first = new StubResolver();
        $second = new StubResolver(new Endpoint('tcp', '10.0.0.2', 8080));
        $resolver = new ChainedServiceResolver([$first, $second]);

        $serviceEndpoint = $resolver->resolve(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'));

        $this->assertNotNull($serviceEndpoint);
        $endpoint = $serviceEndpoint->getEndpoints()[0];
        $this->assertInstanceOf(Endpoint::class, $endpoint);
        $this->assertSame('10.0.0.2', $endpoint->getHost());
        $this->assertSame(1, $first->calls);
    }

    public function testReturnsNullWhenAllResolversFail(): void
    {
        $resolver = new ChainedServiceResolver([
            new StubResolver(),
            new StubResolver(),
        ]);

        $this->assertNull($resolver->resolve(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0')));
    }

    public function testStaticResolverIsPreferredOverDnsResolver(): void
    {
        // 静态地址表优先、DNS 兜底的典型组合
        $resolver = new ChainedServiceResolver([
            new StubResolver(new Endpoint('tcp', '10.0.0.1', 8080)),
            new StubResolver(new Endpoint('tcp', '10.0.0.9', 8080)),
        ]);

        $serviceEndpoint = $resolver->resolve(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'));

        $this->assertNotNull($serviceEndpoint);
        $endpoint = $serviceEndpoint->getEndpoints()[0];
        $this->assertInstanceOf(Endpoint::class, $endpoint);
        $this->assertSame('10.0.0.1:8080', $endpoint->getAddress());
    }
}

/**
 * 固定返回一组端点的桩解析器.
 */
class StubResolver implements ServiceResolverInterface
{
    public int $calls = 0;

    /**
     * @var list<Endpoint>
     */
    private array $endpoints;

    /**
     * @param Endpoint ...$endpoints
     */
    public function __construct(Endpoint ...$endpoints)
    {
        $this->endpoints = array_values($endpoints);
    }

    public function resolve(ServiceLocatorInterface $serviceLocator): ?ServiceEndpoint
    {
        ++$this->calls;

        return [] === $this->endpoints ? null : new ServiceEndpoint($this->endpoints);
    }
}
