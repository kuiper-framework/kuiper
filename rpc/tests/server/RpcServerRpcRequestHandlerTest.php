<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server;

use kuiper\rpc\exception\JsonRpcServerException;
use kuiper\rpc\JsonRpcErrorCode;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\server\RpcServerRpcRequestHandler;
use kuiper\rpc\server\ServiceRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

class RpcServerRpcRequestHandlerTest extends TestCase
{
    private RpcServerRpcRequestHandler $handler;
    private ServiceRegistry $registry;
    private TestResponseFactory $responseFactory;

    protected function setUp(): void
    {
        $this->registry = new ServiceRegistry();
        $this->responseFactory = new TestResponseFactory();
        $this->handler = new RpcServerRpcRequestHandler(
            $this->registry,
            $this->responseFactory
        );
    }

    public function testServeReturnsCorrectResult(): void
    {
        $service = new TestGreetingService();
        $this->registry->register('TestService', $service);

        $locator = new ServiceLocatorImpl('TestService', 'default', '1.0');
        $rpcMethod = new RpcMethod('TestService', $locator, 'greet', ['name' => 'World']);
        $request = new RpcRequest($rpcMethod);

        $response = $this->handler->handle($request);

        $this->assertNull($response->getError());
        $this->assertEquals(['Hello, World'], $response->getResult());
    }

    public function testHandleReturnsErrorWhenServiceNotFound(): void
    {
        $locator = new ServiceLocatorImpl('NonExistent', 'default', '1.0');
        $rpcMethod = new RpcMethod('NonExistent', $locator, 'greet', []);
        $request = new RpcRequest($rpcMethod);

        $response = $this->handler->handle($request);

        $this->assertErrorCode(JsonRpcErrorCode::METHOD_NOT_FOUND, $response);
    }

    public function testMethodNotFoundReturnsMethodNotFound(): void
    {
        $this->registry->register('TestService', new TestGreetingService());

        $response = $this->handler->handle($this->createRequest('missing', []));

        $this->assertErrorCode(JsonRpcErrorCode::METHOD_NOT_FOUND, $response);
    }

    public function testInvalidParameterReturnsInvalidParams(): void
    {
        $this->registry->register('TestService', new TestGreetingService());

        $response = $this->handler->handle($this->createRequest('greet', ['name' => 123]));

        $this->assertErrorCode(JsonRpcErrorCode::INVALID_PARAMS, $response);
    }

    public function testExplicitNullForNullableParameterIsAccepted(): void
    {
        $this->registry->register('TestService', new TestGreetingService());

        $response = $this->handler->handle($this->createRequest('nullable', ['name' => null]));

        $this->assertNull($response->getError());
        $this->assertSame([null], $response->getResult());
    }

    public function testInfrastructureMethodsAreNotExposed(): void
    {
        $this->registry->register('TestService', new TestGreetingService());

        $response = $this->handler->handle($this->createRequest('setLogger', ['logger' => null]));

        $this->assertErrorCode(JsonRpcErrorCode::METHOD_NOT_FOUND, $response);
    }

    public function testBusinessExceptionIsReportedAsInternalError(): void
    {
        // 业务方法自己抛出的异常不是“参数非法”，应归为服务端内部错误
        $this->registry->register('TestService', new TestFailingService());

        $response = $this->handler->handle($this->createRequest('boom', []));

        $this->assertErrorCode(JsonRpcErrorCode::INTERNAL_ERROR, $response);
    }

    private function createRequest(string $methodName, array $arguments): RpcRequest
    {
        $locator = new ServiceLocatorImpl('TestService', 'default', '1.0');

        return new RpcRequest(new RpcMethod('TestService', $locator, $methodName, $arguments));
    }

    private function assertErrorCode(JsonRpcErrorCode $errorCode, \kuiper\rpc\message\RpcResponseInterface $response): void
    {
        $error = $response->getError();
        $this->assertInstanceOf(JsonRpcServerException::class, $error);
        $this->assertSame($errorCode, $error->getErrorCode());
    }
}

class TestGreetingService implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function greet(string $name): string
    {
        return 'Hello, '.$name;
    }

    public function nullable(?string $name): ?string
    {
        return $name;
    }
}

class TestFailingService
{
    public function boom(): string
    {
        throw new \InvalidArgumentException('business failure');
    }
}

class TestResponseFactory implements \kuiper\rpc\server\RpcServerResponseFactoryInterface
{
    public ?\kuiper\rpc\message\RpcRequestInterface $lastRequest = null;
    public mixed $lastResult = null;
    public ?\Throwable $lastError = null;

    public function createResponse(\kuiper\rpc\message\RpcRequestInterface $request, mixed $result): \kuiper\rpc\message\RpcResponseInterface
    {
        $this->lastRequest = $request;
        $this->lastResult = $result;

        return new RpcResponse($request, is_array($result) ? $result : [$result]);
    }

    public function createResultResponse(\kuiper\rpc\message\RpcRequestInterface $request, array $results): \kuiper\rpc\message\RpcResponseInterface
    {
        $this->lastRequest = $request;
        $this->lastResult = $results;

        return new RpcResponse($request, $results);
    }

    public function createErrorResponse(\kuiper\rpc\message\RpcRequestInterface $request, \Throwable $error): \kuiper\rpc\message\RpcResponseInterface
    {
        $this->lastRequest = $request;
        $this->lastError = $error;

        return new RpcResponse($request, [], $error);
    }
}
