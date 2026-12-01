<?php

declare(strict_types=1);

namespace kuiper\web\test;

use kuiper\TestCase;
use kuiper\web\security\UserIdentity;
use kuiper\web\session\SessionInterface;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Uri;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

abstract class WebTestCase extends TestCase
{
    use MockeryPHPUnitIntegration;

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
     * 使用 Mockery 创建 Mock 会话.
     */
    protected function mockSession(array $data = []): SessionInterface
    {
        $session = \Mockery::mock(SessionInterface::class);

        // Mockery 按注册顺序匹配期望：先注册具体 key 的期望，使其优先于后面的通配默认行为
        // （Prophecy 按匹配精度择优，与注册顺序无关；迁移到 Mockery 必须调整注册顺序）
        foreach ($data as $key => $value) {
            $session->shouldReceive('has')->with($key)->andReturn(true);
            $session->shouldReceive('get')->with($key)->andReturn($value);
        }

        // 设置默认行为
        $session->shouldReceive('has')->with(\Mockery::type('string'))->andReturn(false);
        $session->shouldReceive('get')->with(\Mockery::type('string'))->andReturn(null);
        $session->shouldReceive('get')->with(\Mockery::type('string'), \Mockery::any())->andReturn(null);

        return $session;
    }

    /**
     * 创建 Mock 用户身份.
     *
     * @param int    $id    用户 ID（仅用于兼容，不会在接口中使用）
     * @param string $name  用户名称（将用作 username）
     * @param array  $roles 角色列表（将用作 authorities）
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
     * 使用 Mockery 创建 Mock 用户身份.
     *
     * @param int    $id    用户 ID（仅用于兼容，不会在接口中使用）
     * @param string $name  用户名称（将用作 username）
     * @param array  $roles 角色列表（将用作 authorities）
     */
    protected function mockUserIdentity(int $id = 1, string $name = 'test', array $roles = []): UserIdentity
    {
        $identity = \Mockery::mock(UserIdentity::class);

        // 只配置接口中存在的方法（与 createMockUserIdentity 保持一致）
        $identity->shouldReceive('getUsername')->andReturn($name);
        $identity->shouldReceive('getAuthorities')->andReturn($roles);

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
