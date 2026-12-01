<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\client\middleware;

use kuiper\rpc\client\middleware\ServiceDiscovery;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\RpcRequestHandlerInterface;
use kuiper\rpc\servicediscovery\ServiceEndpoint;
use kuiper\rpc\servicediscovery\ServiceResolverInterface;
use kuiper\rpc\transporter\Endpoint;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

class ServiceDiscoveryTest extends TestCase
{
    public function testResolvedEndpointKeepsConfiguredPath(): void
    {
        $handler = $this->createHandler(new Endpoint('http', '10.0.0.10', 8080));
        $captured = $this->process($handler, Endpoint::fromString('http://127.0.0.1:8080/rpc'));

        // 服务发现只给出 host:port，请求路径沿用客户端配置
        $this->assertSame('http://10.0.0.10:8080/rpc', (string) $captured->getEndpoint());
    }

    public function testPathFromResolverWins(): void
    {
        $handler = $this->createHandler(Endpoint::fromString('http://10.0.0.10:8080/api'));
        $captured = $this->process($handler, Endpoint::fromString('http://127.0.0.1:8080/rpc'));

        $this->assertSame('http://10.0.0.10:8080/api', (string) $captured->getEndpoint());
    }

    public function testRequestWithoutConfiguredEndpoint(): void
    {
        $handler = $this->createHandler(new Endpoint('http', '10.0.0.10', 8080));
        $captured = $this->process($handler, null);

        $this->assertSame('http://10.0.0.10:8080', (string) $captured->getEndpoint());
    }

    public function testRoundRobinAlternatesBetweenEndpoints(): void
    {
        $handler = $this->createHandler(
            new Endpoint('http', '10.0.0.10', 8080),
            new Endpoint('http', '10.0.0.11', 8080)
        );
        $middleware = new ServiceDiscovery($handler->resolver, $this->createNullCache(), 'round_robin');

        $first = $this->processWith($middleware, $handler, null)->getEndpoint();
        $second = $this->processWith($middleware, $handler, null)->getEndpoint();

        // 轮询状态跨请求保留（按 locator 缓存负载均衡器实例）
        $this->assertNotEquals((string) $first, (string) $second);
    }

    public function testEqualityAlgorithmIsAccepted(): void
    {
        // equality 原本静默退化为 round_robin，接入 loadbalance SPI 后应作为独立算法被接受
        $handler = $this->createHandler(
            new Endpoint('http', '10.0.0.10', 8080),
            new Endpoint('http', '10.0.0.11', 8080)
        );
        $middleware = new ServiceDiscovery($handler->resolver, $this->createNullCache(), 'equality');

        $captured = $this->processWith($middleware, $handler, null);

        $this->assertContains((string) $captured->getEndpoint(), ['http://10.0.0.10:8080', 'http://10.0.0.11:8080']);
    }

    public function testUnknownLoadBalanceAlgorithmRejected(): void
    {
        $handler = $this->createHandler(new Endpoint('http', '10.0.0.10', 8080));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown load balance algorithm "least_conn"');

        new ServiceDiscovery($handler->resolver, $this->createNullCache(), 'least_conn');
    }

    public function testCacheKeyIsPsr16CompliantAndSetCarriesTtl(): void
    {
        // 服务定位器形如 ns:name:version，`:` 是 PSR-16 保留字符，直接作键会被合规实现拒绝；
        // set 不带 TTL 的地址表永不过期，实例下线后无法自愈
        $handler = $this->createHandler(new Endpoint('http', '10.0.0.10', 8080));
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturn(null);
        $cache->expects($this->once())
            ->method('set')
            ->with(
                // 只允许 PSR-16 非保留字符（`-` 为清洗后的替代符，`:` 等保留字符不得出现）
                $this->callback(static fn ($key): bool => is_string($key) && 1 === preg_match('/^[A-Za-z0-9_.-]+$/', $key)),
                $this->isInstanceOf(ServiceEndpoint::class),
                60
            );

        $middleware = new ServiceDiscovery($handler->resolver, $cache);

        $middleware->process($this->createRequest(Endpoint::fromString('http://127.0.0.1:8080')), $handler);
    }

    /**
     * @return RpcRequestInterface 传给下游 handler 的请求
     */
    private function process(CapturingHandler $handler, ?Endpoint $configured): RpcRequestInterface
    {
        $middleware = new ServiceDiscovery($handler->resolver, $this->createNullCache());

        return $this->processWith($middleware, $handler, $configured);
    }

    private function processWith(ServiceDiscovery $middleware, CapturingHandler $handler, ?Endpoint $configured): RpcRequestInterface
    {
        $middleware->process($this->createRequest($configured), $handler);

        return $handler->request;
    }

    private function createNullCache(): CacheInterface
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturn(null);

        return $cache;
    }

    private function createHandler(Endpoint ...$endpoints): CapturingHandler
    {
        return new CapturingHandler(new class($endpoints) implements ServiceResolverInterface {
            /**
             * @param Endpoint[] $endpoints
             */
            public function __construct(private readonly array $endpoints)
            {
            }

            public function resolve(\kuiper\rpc\message\ServiceLocatorInterface $serviceLocator): ServiceEndpoint
            {
                return new ServiceEndpoint($this->endpoints);
            }
        });
    }

    private function createRequest(?Endpoint $endpoint): RpcRequestInterface
    {
        return new RpcRequest(
            new RpcMethod('Demo', new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'), 'query', ['id' => 1]),
            [],
            $endpoint
        );
    }
}

class CapturingHandler implements RpcRequestHandlerInterface
{
    public RpcRequestInterface $request;

    public function __construct(public readonly ServiceResolverInterface $resolver)
    {
    }

    public function handle(RpcRequestInterface $request): RpcResponseInterface
    {
        $this->request = $request;

        return new RpcResponse($request, [1]);
    }
}
