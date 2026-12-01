<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\servicediscovery;

use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\servicediscovery\dns\DnsResolverInterface;
use kuiper\rpc\servicediscovery\dns\NativeDnsResolver;
use kuiper\rpc\servicediscovery\DnsServiceResolver;
use kuiper\rpc\transporter\Endpoint;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type DnsRecord from DnsResolverInterface
 */
class DnsServiceResolverTest extends TestCase
{
    public function testDefaultTemplateUsesNamespaceAndServerSegment(): void
    {
        $dns = new FakeDnsResolver();
        $resolver = new DnsServiceResolver($dns);

        $resolver->resolve(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'));

        // 默认模板 `{namespace}-{server}`：name 按点拆分，取最后一段作为 server
        $this->assertSame(['demo-demoservice'], $dns->queries);
    }

    public function testCustomTemplateSupportsLocatorPlaceholders(): void
    {
        $dns = new FakeDnsResolver();
        $resolver = new DnsServiceResolver(
            $dns,
            '{name}.{version}.{namespace}.svc.cluster.local'
        );

        $resolver->resolve(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'));

        $this->assertSame(['demo.demoservice.1.0.demo.svc.cluster.local'], $dns->queries);
    }

    public function testQueryPrefixIsPrepended(): void
    {
        $dns = new FakeDnsResolver();
        $resolver = new DnsServiceResolver($dns, queryPrefix: '_demo._tcp.');

        $resolver->resolve(new ServiceLocatorImpl('DemoService', 'demo', '1.0'));

        $this->assertSame(['_demo._tcp.demo-demoservice'], $dns->queries);
    }

    public function testResolveMapsSrvRecordsToEndpoints(): void
    {
        $dns = new FakeDnsResolver([
            ['target' => '10.0.0.1', 'port' => 8080, 'weight' => 100, 'ttl' => 60],
            ['target' => '10.0.0.2', 'port' => 8081, 'weight' => 200, 'ttl' => 60],
        ]);
        $resolver = new DnsServiceResolver($dns);

        $serviceEndpoint = $resolver->resolve(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'));

        $this->assertNotNull($serviceEndpoint);
        $endpoints = $serviceEndpoint->getEndpoints();
        $this->assertCount(2, $endpoints);
        $first = $endpoints[0];
        $this->assertInstanceOf(Endpoint::class, $first);
        // 原断言「默认 tcp」固化了缺陷：客户端 CodecRegistry 只有 HTTP codec，
        // 默认生成 tcp endpoint 会在 codec 查找时抛 "No request codec found for protocol 'tcp'"
        $this->assertSame('http', $first->getProtocol());
        $this->assertSame('10.0.0.1', $first->getHost());
        $this->assertSame(8080, $first->getPort());
        $this->assertSame(100, $first->getOption('weight'));

        $second = $endpoints[1];
        $this->assertInstanceOf(Endpoint::class, $second);
        $this->assertSame('10.0.0.2:8081', $second->getAddress());
        $this->assertSame(200, $second->getOption('weight'));
    }

    public function testResolveReturnsNullWhenDnsHasNoRecords(): void
    {
        $resolver = new DnsServiceResolver(new FakeDnsResolver());

        $this->assertNull($resolver->resolve(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0')));
    }

    public function testProtocolIsConfigurable(): void
    {
        $dns = new FakeDnsResolver([
            ['target' => '10.0.0.1', 'port' => 8080, 'weight' => 0, 'ttl' => 60],
        ]);
        $resolver = new DnsServiceResolver($dns, protocol: 'http');

        $serviceEndpoint = $resolver->resolve(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'));

        $this->assertNotNull($serviceEndpoint);
        $endpoint = $serviceEndpoint->getEndpoints()[0];
        $this->assertInstanceOf(Endpoint::class, $endpoint);
        $this->assertSame('http', $endpoint->getProtocol());
    }

    public function testCreateFallsBackToNativeDnsResolver(): void
    {
        if (class_exists('Net_DNS2_Resolver')) {
            $this->markTestSkipped('netdns2 扩展已安装，无法验证回退路径');
        }

        // 本环境未安装 netdns2，create() 应自动回退到原生实现
        $resolver = DnsServiceResolver::create();
        $dnsResolver = (new \ReflectionProperty(DnsServiceResolver::class, 'dnsResolver'))->getValue($resolver);

        $this->assertInstanceOf(NativeDnsResolver::class, $dnsResolver);
    }
}

/**
 * 记录查询主机名的假 DNS 解析器.
 *
 * @phpstan-import-type DnsRecord from DnsResolverInterface
 */
class FakeDnsResolver implements DnsResolverInterface
{
    /**
     * @var list<string>
     */
    public array $queries = [];

    /**
     * @var list<DnsRecord>
     */
    private array $records;

    /**
     * @param list<DnsRecord> $records
     */
    public function __construct(array $records = [])
    {
        $this->records = $records;
    }

    public function resolve(string $hostname): array
    {
        $this->queries[] = $hostname;

        return $this->records;
    }
}
