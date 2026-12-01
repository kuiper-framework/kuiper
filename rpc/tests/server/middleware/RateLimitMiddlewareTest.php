<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server\middleware;

use kuiper\rpc\exception\RateLimitExceededException;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\server\middleware\fixtures\CollectingLogger;
use kuiper\rpc\server\middleware\fixtures\RecordingHandler;
use kuiper\rpc\server\middleware\RateLimitMiddleware;
use PHPUnit\Framework\TestCase;

class RateLimitMiddlewareTest extends TestCase
{
    public function testRequestsWithinBurstAreAllowed(): void
    {
        // 每分钟 1 个令牌，测试期间几乎不会补充
        $middleware = new RateLimitMiddleware('1/m', 2);
        $request = $this->createRequest(['client_ip' => '10.0.0.1']);

        $response = $middleware->process($request, new RecordingHandler());
        $this->assertSame(['ok' => true], $response->getResult());

        $response = $middleware->process($request, new RecordingHandler());
        $this->assertSame(['ok' => true], $response->getResult());
    }

    public function testExceedingBurstIsRejected(): void
    {
        $middleware = new RateLimitMiddleware('1/m', 1);
        $request = $this->createRequest(['client_ip' => '10.0.0.1']);

        $middleware->process($request, new RecordingHandler());

        try {
            $middleware->process($request, new RecordingHandler());
            $this->fail('Expected RateLimitExceededException');
        } catch (RateLimitExceededException $e) {
            $this->assertSame('Rate limit exceeded: 1/m', $e->getMessage());
            $this->assertNotNull($e->getRetryAfter());
            // 每分钟 1 个令牌，至少需要等待 1 秒
            $this->assertGreaterThanOrEqual(1, $e->getRetryAfter());
        }
    }

    public function testEachClientHasItsOwnBucket(): void
    {
        $middleware = new RateLimitMiddleware('1/m', 1);

        $middleware->process($this->createRequest(['client_ip' => '10.0.0.1']), new RecordingHandler());

        // 另一个客户端仍然可以正常请求
        $response = $middleware->process($this->createRequest(['client_ip' => '10.0.0.2']), new RecordingHandler());
        $this->assertSame(['ok' => true], $response->getResult());
    }

    public function testCustomClientIdentifierAttributeIsUsed(): void
    {
        $middleware = new RateLimitMiddleware('1/m', 1, 'user_id');

        $middleware->process($this->createRequest(['user_id' => 'u-1']), new RecordingHandler());

        $this->expectException(RateLimitExceededException::class);

        $middleware->process($this->createRequest(['user_id' => 'u-1']), new RecordingHandler());
    }

    public function testMissingClientIdIsAllowedFailOpen(): void
    {
        // 原实现把无 IP 的客户端归入共享的 'unknown' 桶（自定义标识缺失归入 'default'），
        // 单个高频调用方可耗尽全局配额误伤所有无标识客户端；现在 fail-open 放行
        $middleware = new RateLimitMiddleware('1/m', 1);

        $response = $middleware->process($this->createRequest(), new RecordingHandler());
        $this->assertSame(['ok' => true], $response->getResult());

        // 第二次仍放行（未共享限流桶），并记录告警
        $logger = new CollectingLogger();
        $middleware->setLogger($logger);
        $response = $middleware->process($this->createRequest(), new RecordingHandler());
        $this->assertSame(['ok' => true], $response->getResult());
        $this->assertGreaterThan(0, $logger->countByLevel('warning'));
    }

    public function testMissingCustomIdentifierIsAllowedFailOpen(): void
    {
        $middleware = new RateLimitMiddleware('1/m', 1, 'user_id');

        $response = $middleware->process($this->createRequest(), new RecordingHandler());

        $this->assertSame(['ok' => true], $response->getResult());
    }

    public function testInvalidRateIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RateLimitMiddleware('10x');
    }

    public function testExceedingIsLogged(): void
    {
        $logger = new CollectingLogger();
        $middleware = new RateLimitMiddleware('1/m', 1);
        $middleware->setLogger($logger);
        $request = $this->createRequest(['client_ip' => '10.0.0.1']);

        $middleware->process($request, new RecordingHandler());

        try {
            $middleware->process($request, new RecordingHandler());
        } catch (RateLimitExceededException) {
            // 预期异常
        }

        $this->assertGreaterThan(0, $logger->countByLevel('warning'));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createRequest(array $attributes = []): RpcRequest
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', []);

        return new RpcRequest($rpcMethod, $attributes);
    }
}
