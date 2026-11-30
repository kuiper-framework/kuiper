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

    /**
     * @return RpcRequestInterface 传给下游 handler 的请求
     */
    private function process(CapturingHandler $handler, ?Endpoint $configured): RpcRequestInterface
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturn(null);
        $middleware = new ServiceDiscovery($handler->resolver, $cache);

        $middleware->process($this->createRequest($configured), $handler);

        return $handler->request;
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
