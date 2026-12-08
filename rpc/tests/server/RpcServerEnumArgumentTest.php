<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server;

use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\rpc\exception\JsonRpcServerException;
use kuiper\rpc\JsonRpcErrorCode;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\server\RpcArgumentResolver;
use kuiper\rpc\server\RpcArgumentValidator;
use kuiper\rpc\server\RpcServerResponseFactoryInterface;
use kuiper\rpc\server\RpcServerRpcRequestHandler;
use kuiper\rpc\server\ServiceRegistry;
use kuiper\serializer\normalizer\PhpEnumNormalizer;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;

/**
 * enum 参数端到端：resolver 还原 → validator 放行（TODO #48）.
 *
 * 0.8 调用方（tars-gen 0.7 生成的 servant）给 enum 参数传枚举名或 backing value，
 * 0.9 修复前原样透传到 validator，响应是 -32602 "string given"。
 */
class RpcServerEnumArgumentTest extends TestCase
{
    private RpcServerRpcRequestHandler $handler;

    protected function setUp(): void
    {
        $registry = new ServiceRegistry();
        $registry->register('TestService', new EnumAuthService());
        $this->handler = new RpcServerRpcRequestHandler(
            $registry,
            new EnumTestResponseFactory(),
            new RpcArgumentValidator(),
            new RpcArgumentResolver(
                new Serializer(normalizers: [\UnitEnum::class => new PhpEnumNormalizer()]),
                ReflectionDocBlockFactory::getInstance(),
            ),
        );
    }

    public function testEnumNameAndBackingValueArgumentsAreAccepted(): void
    {
        $response = $this->handler->handle($this->createRequest('login', ['Sms', 2]));

        $this->assertNull($response->getError());
        $this->assertSame([EnumAuthType::Sms, EnumAuthScope::Write], $response->getResult());
    }

    public function testEnumNamedArgumentsAreAccepted(): void
    {
        $response = $this->handler->handle($this->createRequest('login', ['type' => 'password', 'scope' => 1]));

        $this->assertNull($response->getError());
        $this->assertSame([EnumAuthType::Password, EnumAuthScope::Read], $response->getResult());
    }

    public function testUnknownEnumNameIsInvalidParams(): void
    {
        $response = $this->handler->handle($this->createRequest('login', ['Nope', 1]));

        $error = $response->getError();
        $this->assertInstanceOf(JsonRpcServerException::class, $error);
        $this->assertSame(JsonRpcErrorCode::INVALID_PARAMS, $error->getErrorCode());
        $this->assertStringContainsString('Nope', $error->getMessage());
    }

    private function createRequest(string $methodName, array $arguments): RpcRequest
    {
        $locator = new ServiceLocatorImpl('TestService', 'default', '1.0');

        return new RpcRequest(new RpcMethod('TestService', $locator, $methodName, $arguments));
    }
}

enum EnumAuthType: string
{
    case Password = 'password';
    case Sms = 'sms';
}

enum EnumAuthScope: int
{
    case Read = 1;
    case Write = 2;
}

class EnumAuthService
{
    /**
     * @return array{EnumAuthType, EnumAuthScope}
     */
    public function login(EnumAuthType $type, EnumAuthScope $scope): array
    {
        return [$type, $scope];
    }
}

class EnumTestResponseFactory implements RpcServerResponseFactoryInterface
{
    public function createResponse(RpcRequestInterface $request, mixed $result): RpcResponseInterface
    {
        return new RpcResponse($request, is_array($result) ? $result : [$result]);
    }

    public function createResultResponse(RpcRequestInterface $request, array $results): RpcResponseInterface
    {
        return new RpcResponse($request, $results);
    }

    public function createErrorResponse(RpcRequestInterface $request, \Throwable $error): RpcResponseInterface
    {
        return new RpcResponse($request, [], $error);
    }
}
