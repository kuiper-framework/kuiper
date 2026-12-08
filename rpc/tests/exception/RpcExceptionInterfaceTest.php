<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\exception;

use kuiper\rpc\exception\AuthenticationException;
use kuiper\rpc\exception\CodecNotFoundException;
use kuiper\rpc\exception\ConnectionException;
use kuiper\rpc\exception\JsonRpcServerException;
use kuiper\rpc\exception\RateLimitExceededException;
use kuiper\rpc\exception\RequestException;
use kuiper\rpc\exception\ResolveAddressFailedException;
use kuiper\rpc\exception\RpcExceptionInterface;
use kuiper\rpc\exception\RpcResponseException;
use kuiper\rpc\exception\TimedOutException;
use kuiper\rpc\exception\UnsupportedTransportException;
use kuiper\rpc\JsonRpcErrorCode;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\transporter\TransporterInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * rpc 异常的公共标记接口（TODO #58）.
 *
 * 业务 handler 里 `catch (\RuntimeException)` 区分业务错误时会把传输层连接失败
 * 一并吞掉；有了标记接口，可以先 `catch (RpcExceptionInterface)` 重抛再处理业务异常。
 */
class RpcExceptionInterfaceTest extends TestCase
{
    /**
     * 异常类 => 直接父类：标记接口不得改动既有继承链.
     *
     * @return array<string, array{class-string, class-string}>
     */
    public static function exceptionClassProvider(): array
    {
        return [
            'AuthenticationException' => [AuthenticationException::class, \RuntimeException::class],
            'CodecNotFoundException' => [CodecNotFoundException::class, \RuntimeException::class],
            'ConnectionException' => [ConnectionException::class, \RuntimeException::class],
            'JsonRpcServerException' => [JsonRpcServerException::class, \RuntimeException::class],
            'RateLimitExceededException' => [RateLimitExceededException::class, \RuntimeException::class],
            'RequestException' => [RequestException::class, \RuntimeException::class],
            'ResolveAddressFailedException' => [ResolveAddressFailedException::class, \RuntimeException::class],
            'RpcResponseException' => [RpcResponseException::class, \RuntimeException::class],
            'TimedOutException' => [TimedOutException::class, ConnectionException::class],
            'UnsupportedTransportException' => [UnsupportedTransportException::class, \RuntimeException::class],
        ];
    }

    #[DataProvider('exceptionClassProvider')]
    public function testExceptionImplementsMarkerWithoutChangingInheritance(string $class, string $parent): void
    {
        $this->assertTrue(is_subclass_of($class, RpcExceptionInterface::class), $class.' must implement RpcExceptionInterface');
        $this->assertSame($parent, get_parent_class($class));
        $this->assertTrue(is_subclass_of($class, \RuntimeException::class));
    }

    public function testEveryPackageExceptionImplementsMarker(): void
    {
        // 扫源码目录：新增异常漏标会在此失败
        foreach (glob(__DIR__.'/../../src/exception/*.php') ?: [] as $file) {
            $class = 'kuiper\\rpc\\exception\\'.basename($file, '.php');
            if (interface_exists($class)) {
                continue;
            }
            $this->assertTrue(is_subclass_of($class, RpcExceptionInterface::class), $class.' must implement RpcExceptionInterface');
        }
    }

    public function testRpcFailuresAreNotSwallowedByBusinessCatch(): void
    {
        // 收窄 catch 面的适配方式：RPC 框架异常先重抛，只把业务异常当业务错误处理
        $handle = static function (callable $call): string {
            try {
                return $call();
            } catch (RpcExceptionInterface $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                return 'business: '.$e->getMessage();
            }
        };

        $this->assertSame('business: invalid order', $handle(static fn (): string => throw new \RuntimeException('invalid order')));

        foreach ($this->rpcFailures() as $failure) {
            try {
                $handle(static fn (): string => throw $failure);
                $this->fail(get_class($failure).' must not be swallowed as a business exception');
            } catch (RpcExceptionInterface $e) {
                $this->assertSame($failure, $e);
            }
        }
    }

    /**
     * @return array<string, RpcExceptionInterface>
     */
    private function rpcFailures(): array
    {
        $transporter = $this->createMock(TransporterInterface::class);
        $request = new RpcRequest(new RpcMethod('Demo', new ServiceLocatorImpl('Demo', '', '1.0'), 'query', []));

        return [
            'connection' => new ConnectionException($transporter, 'connect refused'),
            'timed out' => new TimedOutException($transporter, 'timeout'),
            'request' => new RequestException($transporter, 'bad request'),
            'response' => new RpcResponseException(1011400, null, 'biz error'),
            'authentication' => new AuthenticationException('bad credentials'),
            'rate limit' => new RateLimitExceededException('too many requests', 5),
            'codec not found' => new CodecNotFoundException('http', 'tars'),
            'unsupported transport' => new UnsupportedTransportException('unsupported'),
            'server error' => new JsonRpcServerException(JsonRpcErrorCode::INVALID_PARAMS, 'bad params'),
            'resolve address failed' => new ResolveAddressFailedException($request, 'dns failed'),
        ];
    }
}
