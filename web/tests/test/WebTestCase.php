<?php

declare(strict_types=1);

namespace kuiper\web\test;

use kuiper\TestCase;
use kuiper\web\exception\UnauthorizedException;
use kuiper\web\security\UserIdentity;
use kuiper\web\session\SessionInterface;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\MockObject\MockObject;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;

abstract class WebTestCase extends TestCase
{
    use ProphecyTrait;
    /**
     * 创建测试用的 ServerRequest.
     */
    protected function createServerRequest(array $serverParams = [], array $queryParams = [], array $attributes = [], string $uri = 'http://example.com/test'): ServerRequestInterface
    {
        $request = new ServerRequest(
            serverParams: $serverParams,
            uri: new Uri($uri),
            queryParams: $queryParams
        );

        // 设置 attributes
        foreach ($attributes as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }

        return $request;
    }

    /**
     * 创建测试用的 Response.
     */
    protected function createResponse(int $statusCode = 200, string $body = ''): ResponseInterface
    {
        $response = new \Laminas\Diactoros\Response('php://memory', $statusCode);
        if (!empty($body)) {
            $response->getBody()->write($body);
        }

        return $response;
    }

    /**
     * 创建 Mock 会话.
     *
     * @param array $data 会话数据
     *
     * @return SessionInterface|MockObject
     */
    protected function createMockSession(array $data = []): SessionInterface
    {
        $session = $this->createMock(SessionInterface::class);

        // 设置 has() 默认行为
        $session->method('has')->willReturn(false);

        // 设置 get() 默认行为
        $session->method('get')->willReturn(null);

        // 根据提供的数据设置期望
        foreach ($data as $key => $value) {
            $session->expects($this->any())
                ->method('has')
                ->with($this->equalTo($key))
                ->willReturn(true);

            $session->expects($this->any())
                ->method('get')
                ->with($this->equalTo($key))
                ->willReturn($value);
        }

        return $session;
    }

    /**
     * 使用 Prophecy 创建 Mock 会话.
     */
    protected function prophesizeSession(array $data = []): ObjectProphecy
    {
        $session = $this->prophesize(SessionInterface::class);

        // 设置默认行为
        $session->has(Argument::type('string'))->willReturn(false);
        $session->get(Argument::type('string'))->willReturn(null);
        $session->get(Argument::type('string'), Argument::any())->willReturn(null);

        // 根据提供的数据设置期望
        foreach ($data as $key => $value) {
            $session->has($key)->willReturn(true);
            $session->get($key)->willReturn($value);
        }

        return $session;
    }

    /**
     * 创建 Mock 用户身份.
     *
     * @param int $id 用户 ID（仅用于兼容，不会在接口中使用）
     * @param string $name 用户名称（将用作 username）
     * @param array $roles 角色列表（将用作 authorities）
     */
    protected function createMockUserIdentity(int $id = 1, string $name = 'test', array $roles = []): UserIdentity
    {
        $identity = $this->createMock(UserIdentity::class);

        // 只配置接口中存在的方法
        $identity->method('getUsername')->willReturn($name);
        $identity->method('getAuthorities')->willReturn($roles);

        return $identity;
    }

    /**
     * 使用 Prophecy 创建 Mock 用户身份.
     */
    protected function prophesizeUserIdentity(int $id = 1, string $name = 'test', array $roles = []): ObjectProphecy
    {
        $identity = $this->prophesize(UserIdentity::class);

        $identity->getId()->willReturn($id);
        $identity->getName()->willReturn($name);
        $identity->getRoles()->willReturn($roles);

        return $identity;
    }

    /**
     * 断言异常包含指定消息.
     */
    protected function assertExceptionMessage(string $expectedMessage, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected exception was not thrown');
        } catch (\Throwable $e) {
            $this->assertStringContainsString($expectedMessage, $e->getMessage());
        }
    }

    /**
     * 断言抛出指定异常.
     */
    protected function assertThrows(string $exceptionClass, callable $callback): void
    {
        try {
            $callback();
            $this->fail("Expected exception {$exceptionClass} was not thrown");
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exceptionClass, $e);
        }
    }
}
