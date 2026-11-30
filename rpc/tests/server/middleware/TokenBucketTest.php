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

namespace kuiper\rpc\tests\server\middleware;

use kuiper\rpc\exception\RateLimitExceededException;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\server\middleware\fixtures\RecordingHandler;
use kuiper\rpc\server\middleware\RateLimitMiddleware;
use kuiper\rpc\server\middleware\TokenBucket;
use PHPUnit\Framework\TestCase;

/**
 * 令牌桶（TokenBucket / RateLimitMiddleware）的消耗与补充语义.
 *
 * 已有的 RateLimitMiddlewareTest 覆盖突发（burst）消耗与按客户端隔离；
 * 这里补充 TokenBucket 状态对象与「按时间补充令牌」的边界行为。
 */
class TokenBucketTest extends TestCase
{
    public function testTokenBucketStoresState(): void
    {
        $bucket = new TokenBucket(tokens: 3.5, lastRefillTime: 123.456);

        $this->assertSame(3.5, $bucket->tokens);
        $this->assertSame(123.456, $bucket->lastRefillTime);
    }

    public function testTokenBucketStateIsMutable(): void
    {
        // @internal：桶状态由 RateLimitMiddleware 在请求间就地更新
        $bucket = new TokenBucket(tokens: 1.0, lastRefillTime: 0.0);
        $bucket->tokens = 0.5;
        $bucket->lastRefillTime = 1.0;

        $this->assertSame(0.5, $bucket->tokens);
        $this->assertSame(1.0, $bucket->lastRefillTime);
    }

    public function testTokensRefillOverElapsedTime(): void
    {
        // 每秒补充 10 个令牌，桶容量 1：消耗完后需要等待约 0.1s 才能再次通过
        $middleware = new RateLimitMiddleware('10/s', 1);
        $request = $this->createRequest(['client_ip' => '10.0.0.1']);

        $this->assertSame(['ok' => true], $middleware->process($request, new RecordingHandler())->getResult());

        try {
            $middleware->process($request, new RecordingHandler());
            self::fail('Expected RateLimitExceededException right after the burst is consumed');
        } catch (RateLimitExceededException) {
            // 预期：令牌耗尽
        }

        usleep(200000); // 0.2s * 10 tokens/s = 2 个令牌

        $this->assertSame(['ok' => true], $middleware->process($request, new RecordingHandler())->getResult());
    }

    public function testRefillNeverExceedsBurst(): void
    {
        // 每秒补充 100 个令牌，桶容量 2：等待 0.2s 补充远超容量，但最多只能透支 2 次
        $middleware = new RateLimitMiddleware('100/s', 2);
        $request = $this->createRequest(['client_ip' => '10.0.0.2']);

        // 先消耗掉初始容量
        $middleware->process($request, new RecordingHandler());
        $middleware->process($request, new RecordingHandler());

        try {
            $middleware->process($request, new RecordingHandler());
            self::fail('Expected RateLimitExceededException after burst is consumed');
        } catch (RateLimitExceededException) {
            // 预期
        }

        usleep(200000);

        // 补充被截断在容量 2：两次请求可用，第三次必须被拒绝
        $this->assertSame(['ok' => true], $middleware->process($request, new RecordingHandler())->getResult());
        $this->assertSame(['ok' => true], $middleware->process($request, new RecordingHandler())->getResult());

        $this->expectException(RateLimitExceededException::class);
        $middleware->process($request, new RecordingHandler());
    }

    private function createRequest(array $attributes = []): RpcRequest
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', []);

        return new RpcRequest($rpcMethod, $attributes);
    }
}
