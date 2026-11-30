<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * 验证 Web 请求响应模块文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 */
class RequestResponseTest extends TestCase
{
    private function createRequest(string $method, string $path, array $queryParams = [], array $body = []): ServerRequestInterface
    {
        $factory = new ServerRequestFactory();
        $request = $factory->createServerRequest($method, $path);

        if (!empty($queryParams)) {
            $request = $request->withQueryParams($queryParams);
        }

        if (!empty($body)) {
            $request = $request->withParsedBody($body);
        }

        return $request;
    }

    /**
     * 测试获取请求方法.
     */
    public function testGetRequestMethod(): void
    {
        $request = $this->createRequest('GET', '/test');

        $this->assertEquals('GET', $request->getMethod());

        $postRequest = $this->createRequest('POST', '/test');
        $this->assertEquals('POST', $postRequest->getMethod());
    }

    /**
     * 测试获取查询参数.
     */
    public function testGetQueryParams(): void
    {
        $request = $this->createRequest('GET', '/search', [
            'q' => 'kuiper',
            'page' => '2',
            'limit' => '20',
        ]);

        $params = $request->getQueryParams();

        $this->assertEquals('kuiper', $params['q']);
        $this->assertEquals('2', $params['page']);
        $this->assertEquals('20', $params['limit']);
    }

    /**
     * 测试查询参数默认值处理.
     */
    public function testQueryParamsWithDefaults(): void
    {
        $request = $this->createRequest('GET', '/search', ['q' => 'test']);

        $params = $request->getQueryParams();
        $query = $params['q'] ?? '';
        $page = (int) ($params['page'] ?? 1);
        $limit = (int) ($params['limit'] ?? 10);

        $this->assertEquals('test', $query);
        $this->assertEquals(1, $page);
        $this->assertEquals(10, $limit);
    }

    /**
     * 测试获取请求体数据.
     */
    public function testGetParsedBody(): void
    {
        $request = $this->createRequest('POST', '/submit', [], [
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ]);

        $data = $request->getParsedBody();

        $this->assertIsArray($data);
        $this->assertEquals('John Doe', $data['name']);
        $this->assertEquals('john@example.com', $data['email']);
    }

    /**
     * 测试获取请求头.
     */
    public function testGetHeaders(): void
    {
        $request = $this->createRequest('GET', '/test');
        $request = $request
            ->withHeader('User-Agent', 'PHPUnit/Test')
            ->withHeader('Accept', 'application/json');

        $userAgent = $request->getHeaderLine('User-Agent');
        $accept = $request->getHeaderLine('Accept');

        $this->assertEquals('PHPUnit/Test', $userAgent);
        $this->assertEquals('application/json', $accept);
    }

    /**
     * 测试检查请求头是否存在.
     */
    public function testHasHeader(): void
    {
        $request = $this->createRequest('GET', '/test');
        $request = $request->withHeader('Authorization', 'Bearer token123');

        $this->assertTrue($request->hasHeader('Authorization'));
        $this->assertFalse($request->hasHeader('X-Custom-Header'));
    }

    /**
     * 测试 Authorization 头部解析.
     */
    public function testBearerTokenExtraction(): void
    {
        $request = $this->createRequest('GET', '/api/resource');
        $request = $request->withHeader('Authorization', 'Bearer valid-token-123');

        $authHeader = $request->getHeaderLine('Authorization');

        $this->assertStringStartsWith('Bearer ', $authHeader);

        $token = substr($authHeader, 7);
        $this->assertEquals('valid-token-123', $token);
    }

    /**
     * 测试获取所有请求头.
     */
    public function testGetAllHeaders(): void
    {
        $request = $this->createRequest('GET', '/test');
        $request = $request->withHeader('X-Custom', 'value');

        $allHeaders = $request->getHeaders();

        $this->assertIsArray($allHeaders);
        $this->assertArrayHasKey('X-Custom', $allHeaders);
    }

    /**
     * 测试获取 Cookie 参数.
     */
    public function testGetCookieParams(): void
    {
        $request = $this->createRequest('GET', '/test');
        $request = $request->withCookieParams([
            'session_id' => 'abc123',
            'user' => 'john',
        ]);

        $cookies = $request->getCookieParams();

        $this->assertEquals('abc123', $cookies['session_id']);
        $this->assertEquals('john', $cookies['user']);
    }

    /**
     * 测试 Cookie 默认值处理.
     */
    public function testCookieWithDefault(): void
    {
        $request = $this->createRequest('GET', '/test');
        $request = $request->withCookieParams([]);

        $cookies = $request->getCookieParams();
        $sessionId = $cookies['session_id'] ?? null;

        $this->assertNull($sessionId);
    }

    /**
     * 测试获取服务器参数.
     */
    public function testGetServerParams(): void
    {
        // Slim PSR-7 不支持 withServerParams，但支持 getServerParams
        $request = $this->createRequest('GET', '/test');

        $serverParams = $request->getServerParams();

        $this->assertIsArray($serverParams);
    }

    /**
     * 测试客户端 IP 获取逻辑.
     */
    public function testClientIpExtraction(): void
    {
        // 模拟客户端 IP 获取逻辑
        $serverParams = [
            'REMOTE_ADDR' => '10.0.0.1',
        ];

        $ip = $serverParams['REMOTE_ADDR'] ?? '0.0.0.0';

        $this->assertEquals('10.0.0.1', $ip);
    }

    /**
     * 测试响应状态码设置.
     */
    public function testResponseStatusCode(): void
    {
        $response = new Response();
        $response = $response->withStatus(200);

        $this->assertEquals(200, $response->getStatusCode());

        $errorResponse = new Response();
        $errorResponse = $errorResponse->withStatus(404);

        $this->assertEquals(404, $errorResponse->getStatusCode());
    }

    /**
     * 测试响应头部设置.
     */
    public function testResponseHeaders(): void
    {
        $response = new Response();
        $response = $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Custom-Header', 'value');

        $this->assertEquals('application/json', $response->getHeaderLine('Content-Type'));
        $this->assertEquals('value', $response->getHeaderLine('X-Custom-Header'));
    }

    /**
     * 测试添加多个相同名称的头部.
     */
    public function testResponseWithAddedHeader(): void
    {
        $response = new Response();
        $response = $response->withAddedHeader('Set-Cookie', 'name=value; Path=/');

        $this->assertTrue($response->hasHeader('Set-Cookie'));
    }

    /**
     * 测试缓存控制头部.
     */
    public function testCacheControlHeader(): void
    {
        $response = new Response();
        $response = $response->withHeader('Cache-Control', 'public, max-age=3600');

        $this->assertStringContainsString('max-age=3600', $response->getHeaderLine('Cache-Control'));
    }

    /**
     * 测试 JSON 响应格式.
     */
    public function testJsonResponseFormat(): void
    {
        $data = [
            'data' => [
                ['id' => 1, 'name' => 'Alice'],
                ['id' => 2, 'name' => 'Bob'],
            ],
            'meta' => [
                'total' => 2,
                'page' => 1,
            ],
        ];

        $response = new Response();
        $response->getBody()->write(json_encode($data));
        $response = $response->withHeader('Content-Type', 'application/json');

        $this->assertEquals('application/json', $response->getHeaderLine('Content-Type'));

        $body = json_decode((string) $response->getBody(), true);
        $this->assertCount(2, $body['data']);
        $this->assertEquals(2, $body['meta']['total']);
    }

    /**
     * 测试错误响应格式.
     */
    public function testErrorResponseFormat(): void
    {
        $errorData = [
            'error' => 'Validation failed',
            'messages' => [
                'name' => 'Name is required',
                'email' => 'Email is invalid',
            ],
        ];

        $response = new Response();
        $response->getBody()->write(json_encode($errorData));
        $response = $response->withStatus(422);

        $this->assertEquals(422, $response->getStatusCode());

        $body = json_decode((string) $response->getBody(), true);
        $this->assertEquals('Validation failed', $body['error']);
    }

    /**
     * 测试重定向响应.
     */
    public function testRedirectResponse(): void
    {
        $response = new Response();
        $response = $response
            ->withStatus(302)
            ->withHeader('Location', '/target');

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertEquals('/target', $response->getHeaderLine('Location'));
    }

    /**
     * 测试下载响应头部.
     */
    public function testDownloadResponseHeaders(): void
    {
        $content = 'File content';
        $response = new Response();
        $response->getBody()->write($content);
        $response = $response
            ->withHeader('Content-Type', 'text/plain')
            ->withHeader('Content-Disposition', 'attachment; filename="file.txt"')
            ->withHeader('Content-Length', (string) strlen($content));

        $this->assertEquals('text/plain', $response->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('attachment', $response->getHeaderLine('Content-Disposition'));
        $this->assertEquals(strlen($content), $response->getHeaderLine('Content-Length'));
    }

    /**
     * 测试请求 URI 获取.
     */
    public function testGetRequestUri(): void
    {
        $request = $this->createRequest('GET', '/test/path');

        $uri = (string) $request->getUri();

        $this->assertStringContainsString('/test/path', $uri);
    }

    /**
     * 测试协议版本获取.
     */
    public function testGetProtocolVersion(): void
    {
        $request = $this->createRequest('GET', '/test');

        $protocol = $request->getProtocolVersion();

        $this->assertIsString($protocol);
    }

    /**
     * 测试统一的响应格式最佳实践.
     */
    public function testUnifiedResponseFormat(): void
    {
        // 成功响应格式
        $successResponse = [
            'success' => true,
            'data' => ['id' => 1, 'name' => 'Test'],
            'meta' => ['page' => 1],
        ];

        $this->assertTrue($successResponse['success']);
        $this->assertArrayHasKey('data', $successResponse);

        // 错误响应格式
        $errorResponse = [
            'success' => false,
            'error' => 'Error message',
            'errors' => ['field' => 'validation error'],
        ];

        $this->assertFalse($errorResponse['success']);
        $this->assertArrayHasKey('error', $errorResponse);
    }

    /**
     * 测试适当 HTTP 状态码的使用.
     */
    public function testAppropriateHttpStatusCodes(): void
    {
        // 常用状态码验证
        $statusCodes = [
            200 => 'OK',
            201 => 'Created',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            404 => 'Not Found',
            422 => 'Unprocessable Entity',
            500 => 'Internal Server Error',
        ];

        foreach ($statusCodes as $code => $name) {
            $response = new Response();
            $response = $response->withStatus($code);
            $this->assertEquals($code, $response->getStatusCode());
        }
    }
}
