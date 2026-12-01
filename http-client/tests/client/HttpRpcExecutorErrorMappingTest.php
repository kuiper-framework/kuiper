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

namespace kuiper\http\client\tests\client;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use kuiper\http\client\attribute\GetMapping;
use kuiper\http\client\attribute\HttpClient;
use kuiper\http\client\HttpClientException;
use kuiper\http\client\HttpRpcExecutorFactory;
use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\rpc\client\RpcResponseFactoryInterface;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;

/**
 * HttpRpcExecutorFactory 的错误映射与执行器契约.
 *
 * 全部用 MockHandler，不发真实网络请求。
 */
class HttpRpcExecutorErrorMappingTest extends TestCase
{
    /**
     * @param array<int, Response|\Throwable> $queue
     */
    private function createExecutorFactory(array $queue): HttpRpcExecutorFactory
    {
        $stack = HandlerStack::create(new MockHandler($queue));

        return new HttpRpcExecutorFactory(
            new Client(['handler' => $stack]),
            HttpRpcErrorDemoClient::class,
            new Serializer(),
            ReflectionDocBlockFactory::getInstance()
        );
    }

    public function testConnectExceptionIsMappedToHttpClientException(): void
    {
        $factory = $this->createExecutorFactory([
            new ConnectException('connection refused', new Request('GET', 'https://api.test/items')),
        ]);

        try {
            $factory->invoke('fetch', []);
            $this->fail('Expected HttpClientException');
        } catch (HttpClientException $e) {
            $this->assertStringStartsWith('Failed to connect: ', $e->getMessage());
            $this->assertInstanceOf(ConnectException::class, $e->getPrevious());
        }
    }

    public function testClientErrorIsMappedToHttpClientException(): void
    {
        $factory = $this->createExecutorFactory([new Response(404, [], 'not found')]);

        try {
            $factory->invoke('fetch', []);
            $this->fail('Expected HttpClientException');
        } catch (HttpClientException $e) {
            $this->assertStringStartsWith('HTTP request failed: ', $e->getMessage());
            $this->assertInstanceOf(ClientException::class, $e->getPrevious());
            $this->assertSame(404, $e->getPrevious()?->getResponse()?->getStatusCode());
        }
    }

    public function testServerErrorIsMappedToHttpClientException(): void
    {
        $factory = $this->createExecutorFactory([new Response(503, [], 'unavailable')]);

        try {
            $factory->invoke('fetch', []);
            $this->fail('Expected HttpClientException');
        } catch (HttpClientException $e) {
            $this->assertStringStartsWith('HTTP request failed: ', $e->getMessage());
            $this->assertInstanceOf(ServerException::class, $e->getPrevious());
        }
    }

    public function testExecutorReturnsTheDecodedResult(): void
    {
        $factory = $this->createExecutorFactory([
            new Response(200, ['Content-Type' => 'application/json'], '{"id":1}'),
        ]);

        $executor = $factory->createExecutor(new \stdClass(), 'fetch', []);

        $this->assertSame(['id' => 1], $executor->execute());
    }

    public function testExecutorExecuteAllReturnsASingleElementArray(): void
    {
        $factory = $this->createExecutorFactory([
            new Response(200, ['Content-Type' => 'application/json'], '{"id":1}'),
        ]);

        $executor = $factory->createExecutor(new \stdClass(), 'fetch', []);

        $this->assertSame([['id' => 1]], $executor->executeAll());
    }

    public function testEmptyResponseBodyIsRejectedForNonNullableReturnType(): void
    {
        // 原断言（testEmptyResponseBodyIsDecodedAsNull）固化了缺陷：fetch(): array
        // 声明非空返回类型，空 body 却静默返回 null，TypeError 推迟到调用方才爆出。
        // 修复后：非空返回类型 + 空 body 立即抛 UnexpectedValueException。
        $factory = $this->createExecutorFactory([new Response(204, [], '')]);

        try {
            $factory->invoke('fetch', []);
            $this->fail('Expected UnexpectedValueException');
        } catch (\UnexpectedValueException $e) {
            $this->assertStringContainsString('declares return type array', $e->getMessage());
        }
    }

    public function testEmptyResponseBodyIsNullForNullableReturnType(): void
    {
        // 无返回类型声明（或可空返回类型）时，空 body 合法地返回 null
        $factory = new HttpRpcExecutorFactory(
            new Client(['handler' => HandlerStack::create(new MockHandler([new Response(204, [], '')]))]),
            NullableReturnDemoClient::class,
            new Serializer(),
            ReflectionDocBlockFactory::getInstance()
        );

        $this->assertNull($factory->invoke('fetch', []));
    }

    public function testNonJsonResponseIsReturnedAsRawString(): void
    {
        $factory = $this->createExecutorFactory([
            new Response(200, ['Content-Type' => 'text/plain'], 'plain body'),
        ]);

        $executor = $factory->createExecutor(new \stdClass(), 'fetchText', []);

        $this->assertSame('plain body', $executor->execute());
    }

    public function testRpcErrorResponseIsThrown(): void
    {
        $factory = new HttpRpcExecutorFactory(
            new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], '{}')]))]),
            HttpRpcErrorDemoClient::class,
            new Serializer(),
            ReflectionDocBlockFactory::getInstance(),
            new ErrorRpcResponseFactory()
        );

        // 修复前：错误响应被静默转成 null 返回（只有代理的返回类型检查才会以 TypeError 暴露）
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('biz failed');
        $factory->invoke('fetch', []);
    }

    public function testRpcResultIsReadFromEmptyNameKey(): void
    {
        $factory = new HttpRpcExecutorFactory(
            new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], '{}')]))]),
            HttpRpcErrorDemoClient::class,
            new Serializer(),
            ReflectionDocBlockFactory::getInstance(),
            new EmptyNameKeyResponseFactory()
        );

        // TARS 协议把返回值放在 '' 键；修复前只读 $result[0]，此处会得到 null
        $this->assertSame('the-return-value', $factory->invoke('fetch', []));
    }
}

#[HttpClient(url: 'https://api.test')]
interface HttpRpcErrorDemoClient
{
    #[GetMapping('/items')]
    public function fetch(): array;

    #[GetMapping('/text')]
    public function fetchText(): string;
}

#[HttpClient(url: 'https://api.test')]
interface NullableReturnDemoClient
{
    #[GetMapping('/nullable')]
    public function fetch();
}

class ErrorRpcResponseFactory implements RpcResponseFactoryInterface
{
    public function createResponse(RpcRequestInterface $request, mixed $result): RpcResponseInterface
    {
        return new RpcResponse($request, [], new \RuntimeException('biz failed'));
    }

    public function createErrorResponse(RpcRequestInterface $request, \Throwable $error): RpcResponseInterface
    {
        return new RpcResponse($request, [], $error);
    }
}

class EmptyNameKeyResponseFactory implements RpcResponseFactoryInterface
{
    public function createResponse(RpcRequestInterface $request, mixed $result): RpcResponseInterface
    {
        return new RpcResponse($request, ['' => 'the-return-value', 'total' => 7]);
    }

    public function createErrorResponse(RpcRequestInterface $request, \Throwable $error): RpcResponseInterface
    {
        return new RpcResponse($request, [], $error);
    }
}
