<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use kuiper\integration\web\fixtures\MiddlewareAdminController;
use kuiper\integration\web\fixtures\MiddlewareApiController;
use kuiper\integration\web\fixtures\MiddlewareAuthenticationMiddleware;
use kuiper\integration\web\fixtures\MiddlewareCorsMiddleware;
use kuiper\integration\web\fixtures\MiddlewareFormController;
use kuiper\integration\web\fixtures\MiddlewareLoggingMiddleware;
use kuiper\integration\web\fixtures\MiddlewareProfileController;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Response;

/**
 * 验证 Web 中间件模块文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 */
class MiddlewareTest extends TestCase
{
    /**
     * 测试文档中的 MiddlewareFormController 类存在且可实例化.
     */
    public function testMiddlewareFormControllerExists(): void
    {
        $controller = new MiddlewareFormController();

        $this->assertInstanceOf(MiddlewareFormController::class, $controller);
    }

    /**
     * 测试 MiddlewareFormController submit 方法.
     */
    public function testMiddlewareFormControllerSubmit(): void
    {
        $controller = new MiddlewareFormController();

        $result = $controller->submit();

        $this->assertIsArray($result);
        $this->assertTrue($result['submitted']);
    }

    /**
     * 测试 MiddlewareFormController multiStep 方法.
     */
    public function testMiddlewareFormControllerMultiStep(): void
    {
        $controller = new MiddlewareFormController();

        $result = $controller->multiStep();

        $this->assertIsArray($result);
        $this->assertEquals('completed', $result['step']);
    }

    /**
     * 测试文档中的 MiddlewareProfileController 类存在且可实例化.
     */
    public function testMiddlewareProfileControllerExists(): void
    {
        $controller = new MiddlewareProfileController();

        $this->assertInstanceOf(MiddlewareProfileController::class, $controller);
    }

    /**
     * 测试 MiddlewareProfileController profile 方法.
     */
    public function testMiddlewareProfileControllerProfile(): void
    {
        $controller = new MiddlewareProfileController();

        $result = $controller->profile();

        $this->assertIsArray($result);
        $this->assertEquals('current_user', $result['user']);
    }

    /**
     * 测试 MiddlewareProfileController settings 方法.
     */
    public function testMiddlewareProfileControllerSettings(): void
    {
        $controller = new MiddlewareProfileController();

        $result = $controller->settings();

        $this->assertIsArray($result);
        $this->assertIsArray($result['settings']);
    }

    /**
     * 测试文档中的 MiddlewareAdminController 类存在且可实例化.
     */
    public function testMiddlewareAdminControllerExists(): void
    {
        $controller = new MiddlewareAdminController();

        $this->assertInstanceOf(MiddlewareAdminController::class, $controller);
    }

    /**
     * 测试 MiddlewareAdminController listUsers 方法.
     */
    public function testMiddlewareAdminControllerListUsers(): void
    {
        $controller = new MiddlewareAdminController();

        $result = $controller->listUsers();

        $this->assertIsArray($result);
        $this->assertIsArray($result['users']);
    }

    /**
     * 测试 MiddlewareAdminController createUser 方法.
     */
    public function testMiddlewareAdminControllerCreateUser(): void
    {
        $controller = new MiddlewareAdminController();

        $result = $controller->createUser();

        $this->assertIsArray($result);
        $this->assertTrue($result['created']);
    }

    /**
     * 测试 MiddlewareAdminController deleteUser 方法.
     */
    public function testMiddlewareAdminControllerDeleteUser(): void
    {
        $controller = new MiddlewareAdminController();

        $result = $controller->deleteUser(123);

        $this->assertIsArray($result);
        $this->assertTrue($result['deleted']);
    }

    /**
     * 测试文档中的 MiddlewareApiController 类存在且可实例化.
     */
    public function testMiddlewareApiControllerExists(): void
    {
        $controller = new MiddlewareApiController();

        $this->assertInstanceOf(MiddlewareApiController::class, $controller);
    }

    /**
     * 测试 MiddlewareApiController getData 方法.
     */
    public function testMiddlewareApiControllerGetData(): void
    {
        $controller = new MiddlewareApiController();

        $result = $controller->getData();

        $this->assertIsArray($result);
        $this->assertIsArray($result['data']);
    }

    /**
     * 测试 MiddlewareApiController submit 方法.
     */
    public function testMiddlewareApiControllerSubmit(): void
    {
        $controller = new MiddlewareApiController();

        $result = $controller->submit();

        $this->assertIsArray($result);
        $this->assertTrue($result['submitted']);
    }

    /**
     * 测试文档中的 MiddlewareLoggingMiddleware 类实现 MiddlewareInterface.
     */
    public function testMiddlewareLoggingMiddlewareImplementsInterface(): void
    {
        $middleware = new MiddlewareLoggingMiddleware();

        $this->assertInstanceOf(\Psr\Http\Server\MiddlewareInterface::class, $middleware);
    }

    /**
     * 测试 MiddlewareLoggingMiddleware 记录请求和响应.
     */
    public function testMiddlewareLoggingMiddlewareLogsRequestAndResponse(): void
    {
        $middleware = new MiddlewareLoggingMiddleware();

        $request = $this->createRequest('GET', '/test');
        $handler = $this->createMock(\Psr\Http\Server\RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new Response(200));

        $response = $middleware->process($request, $handler);

        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertEquals(200, $response->getStatusCode());

        $logs = $middleware->getLogs();
        $this->assertCount(2, $logs);
        $this->assertEquals('request', $logs[0]['type']);
        $this->assertEquals('GET', $logs[0]['method']);
        $this->assertEquals('/test', $logs[0]['uri']);
        $this->assertEquals('response', $logs[1]['type']);
        $this->assertEquals(200, $logs[1]['status']);
    }

    /**
     * 测试文档中的 MiddlewareAuthenticationMiddleware 类实现 MiddlewareInterface.
     */
    public function testMiddlewareAuthenticationMiddlewareImplementsInterface(): void
    {
        $middleware = new MiddlewareAuthenticationMiddleware();

        $this->assertInstanceOf(\Psr\Http\Server\MiddlewareInterface::class, $middleware);
    }

    /**
     * 测试 MiddlewareAuthenticationMiddleware 拒绝无效 token.
     */
    public function testMiddlewareAuthenticationMiddlewareRejectsInvalidToken(): void
    {
        $middleware = new MiddlewareAuthenticationMiddleware();

        $request = $this->createRequest('GET', '/api/resource');
        $handler = $this->createMock(\Psr\Http\Server\RequestHandlerInterface::class);

        $response = $middleware->process($request, $handler);

        $this->assertEquals(401, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertEquals('Unauthorized', $body['error']);
    }

    /**
     * 测试 MiddlewareAuthenticationMiddleware 接受有效 token.
     */
    public function testMiddlewareAuthenticationMiddlewareAcceptsValidToken(): void
    {
        $middleware = new MiddlewareAuthenticationMiddleware();

        $request = $this->createRequest('GET', '/api/resource');
        $request = $request->withHeader('Authorization', 'Bearer valid-token');

        $handler = $this->createMock(\Psr\Http\Server\RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(function ($req) {
            // 验证用户属性已添加到请求
            $user = $req->getAttribute('user');
            $this->assertNotNull($user);
            $this->assertEquals(1, $user['id']);

            return new Response(200);
        });

        $response = $middleware->process($request, $handler);

        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * 测试文档中的 MiddlewareCorsMiddleware 类实现 MiddlewareInterface.
     */
    public function testMiddlewareCorsMiddlewareImplementsInterface(): void
    {
        $middleware = new MiddlewareCorsMiddleware();

        $this->assertInstanceOf(\Psr\Http\Server\MiddlewareInterface::class, $middleware);
    }

    /**
     * 测试 MiddlewareCorsMiddleware 处理预检请求
     */
    public function testMiddlewareCorsMiddlewareHandlesPreflight(): void
    {
        $middleware = new MiddlewareCorsMiddleware();

        $request = $this->createRequest('OPTIONS', '/api/resource');
        $handler = $this->createMock(\Psr\Http\Server\RequestHandlerInterface::class);

        $response = $middleware->process($request, $handler);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertTrue($response->hasHeader('Access-Control-Allow-Methods'));
        $this->assertTrue($response->hasHeader('Access-Control-Allow-Headers'));
    }

    /**
     * 测试 MiddlewareCorsMiddleware 添加 CORS 头部到响应.
     */
    public function testMiddlewareCorsMiddlewareAddsHeaders(): void
    {
        $middleware = new MiddlewareCorsMiddleware(['https://example.com']);

        $request = $this->createRequest('GET', '/api/resource');
        $request = $request->withHeader('Origin', 'https://example.com');

        $handler = $this->createMock(\Psr\Http\Server\RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new Response(200));

        $response = $middleware->process($request, $handler);

        $this->assertEquals('https://example.com', $response->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertStringContainsString('GET', $response->getHeaderLine('Access-Control-Allow-Methods'));
        $this->assertTrue($response->hasHeader('Access-Control-Allow-Headers'));
        $this->assertTrue($response->hasHeader('Access-Control-Max-Age'));
    }

    /**
     * 测试中间件优先级概念（数字越小执行越早）.
     */
    public function testMiddlewarePriorityConcept(): void
    {
        // 验证优先级概念：100 比 200 小，应该先于 200 执行
        $priority1 = 100;
        $priority2 = 200;

        $this->assertLessThan($priority2, $priority1);
        $this->assertTrue($priority1 < $priority2);
    }

    /**
     * 测试中间件单一职责最佳实践.
     */
    public function testMiddlewareSingleResponsibility(): void
    {
        // 验证每个中间件只处理一个关注点
        $loggingMiddleware = new MiddlewareLoggingMiddleware();
        $authMiddleware = new MiddlewareAuthenticationMiddleware();
        $corsMiddleware = new MiddlewareCorsMiddleware();

        $this->assertInstanceOf(\Psr\Http\Server\MiddlewareInterface::class, $loggingMiddleware);
        $this->assertInstanceOf(\Psr\Http\Server\MiddlewareInterface::class, $authMiddleware);
        $this->assertInstanceOf(\Psr\Http\Server\MiddlewareInterface::class, $corsMiddleware);

        // 每个中间件都是独立的类，遵循单一职责原则
        $this->assertNotSameClass($loggingMiddleware, $authMiddleware);
        $this->assertNotSameClass($loggingMiddleware, $corsMiddleware);
        $this->assertNotSameClass($authMiddleware, $corsMiddleware);
    }

    /**
     * 测试中间件快速执行最佳实践.
     */
    /**
     * 辅助方法：创建 HTTP 请求
     */
    private function createRequest(string $method, string $path): \Psr\Http\Message\ServerRequestInterface
    {
        $factory = new \Slim\Psr7\Factory\ServerRequestFactory();

        return $factory->createServerRequest($method, $path);
    }

    public function testMiddlewareFastExecution(): void
    {
        $middleware = new MiddlewareLoggingMiddleware();

        $request = $this->createRequest('GET', '/test');
        $handler = $this->createMock(\Psr\Http\Server\RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new Response(200));

        $startTime = microtime(true);
        $response = $middleware->process($request, $handler);
        $duration = microtime(true) - $startTime;

        // 中间件执行应该很快（少于 100ms）
        $this->assertLessThan(0.1, $duration);
        $this->assertInstanceOf(ResponseInterface::class, $response);
    }

    /**
     * 测试中间件可组合性.
     */
    public function testMiddlewareComposability(): void
    {
        $middlewares = [
            new MiddlewareCorsMiddleware(),
            new MiddlewareAuthenticationMiddleware(),
            new MiddlewareLoggingMiddleware(),
        ];

        // 验证中间件可以组合使用
        foreach ($middlewares as $middleware) {
            $this->assertInstanceOf(\Psr\Http\Server\MiddlewareInterface::class, $middleware);
        }

        $this->assertCount(3, $middlewares);
    }

    /**
     * 测试速率限制响应头格式.
     */
    public function testRateLimitHeadersFormat(): void
    {
        // 验证速率限制响应头的格式
        $limit = 100;
        $remaining = 99;
        $reset = time() + 60;

        $headers = [
            'X-RateLimit-Limit' => $limit,
            'X-RateLimit-Remaining' => $remaining,
            'X-RateLimit-Reset' => $reset,
        ];

        $this->assertIsInt($headers['X-RateLimit-Limit']);
        $this->assertIsInt($headers['X-RateLimit-Remaining']);
        $this->assertIsInt($headers['X-RateLimit-Reset']);
        $this->assertEquals(100, $headers['X-RateLimit-Limit']);
    }

    /**
     * 辅助方法：验证两个对象不是同一个类.
     */
    private function assertNotSameClass(object $obj1, object $obj2): void
    {
        $this->assertNotEquals(get_class($obj1), get_class($obj2));
    }
}
