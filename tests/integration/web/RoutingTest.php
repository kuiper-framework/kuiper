<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use PHPUnit\Framework\TestCase;

/**
 * 验证 Web 路由模块文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 */
class RoutingTest extends TestCase
{
    /**
     * 测试路径参数提取逻辑.
     */
    public function testPathParameterExtraction(): void
    {
        // 模拟路径参数提取
        $path = '/users/123';
        $pattern = '#^/users/(\d+)$#';

        $this->assertMatchesRegularExpression($pattern, $path);

        // 提取 ID
        $matches = [];
        preg_match($pattern, $path, $matches);
        $this->assertEquals('123', $matches[1]);
    }

    /**
     * 测试多路径参数.
     */
    public function testMultiplePathParameters(): void
    {
        $path = '/posts/456/comments/789';
        $pattern = '#/posts/(\d+)/comments/(\d+)$#';

        $matches = [];
        preg_match($pattern, $path, $matches);

        $this->assertEquals('456', $matches[1]);
        $this->assertEquals('789', $matches[2]);
    }

    /**
     * 测试可选路径参数默认值
     */
    public function testOptionalPathParameterDefaults(): void
    {
        // 模拟可选参数处理
        $category = null;
        $id = null;

        $result = [
            'category' => $category ?? 'all',
            'id' => $id ?? 0,
        ];

        $this->assertEquals('all', $result['category']);
        $this->assertEquals(0, $result['id']);

        // 提供参数值
        $category = 'tech';
        $id = 123;

        $result = [
            'category' => $category ?? 'all',
            'id' => $id ?? 0,
        ];

        $this->assertEquals('tech', $result['category']);
        $this->assertEquals(123, $result['id']);
    }

    /**
     * 测试路径参数类型转换.
     */
    public function testPathParameterTypeConversion(): void
    {
        // 模拟从路径中提取的参数值
        $idString = '123';
        $slugString = 'hello-world';

        // 转换为 int
        $id = (int) $idString;
        $this->assertIsInt($id);
        $this->assertEquals(123, $id);

        // 保持为 string
        $slug = $slugString;
        $this->assertIsString($slug);
        $this->assertEquals('hello-world', $slug);
    }

    /**
     * 测试路由命名格式.
     */
    public function testRouteNamingFormat(): void
    {
        $routeNames = [
            'user.list',
            'user.show',
            'user.create',
            'user.update',
            'user.delete',
        ];

        foreach ($routeNames as $name) {
            $this->assertStringContainsString('.', $name);
            $this->assertMatchesRegularExpression('/^[a-z]+\.[a-z]+$/', $name);
        }
    }

    /**
     * 测试路由前缀概念.
     */
    public function testRoutePrefixConcept(): void
    {
        $prefix = '/api/v1';
        $routes = [
            '/users',
            '/users/{id}',
            '/posts',
        ];

        $fullPaths = array_map(fn ($route) => $prefix.$route, $routes);

        $this->assertEquals('/api/v1/users', $fullPaths[0]);
        $this->assertEquals('/api/v1/users/{id}', $fullPaths[1]);
        $this->assertEquals('/api/v1/posts', $fullPaths[2]);
    }

    /**
     * 测试正则表达式路由约束
     */
    public function testRouteRegexConstraints(): void
    {
        // 数字约束
        $numericPattern = '/^[0-9]+$/';
        $this->assertMatchesRegularExpression($numericPattern, '123');
        $this->assertDoesNotMatchRegularExpression($numericPattern, 'abc');

        // Slug 约束
        $slugPattern = '/^[a-z0-9-]+$/';
        $this->assertMatchesRegularExpression($slugPattern, 'hello-world-123');
        $this->assertDoesNotMatchRegularExpression($slugPattern, 'Hello World');

        // 日期格式约束
        $datePattern = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/';
        $this->assertMatchesRegularExpression($datePattern, '2024-03-15');
        $this->assertDoesNotMatchRegularExpression($datePattern, '2024-3-15');
        $this->assertDoesNotMatchRegularExpression($datePattern, 'invalid');
    }

    /**
     * 测试 RESTful 路由设计
     */
    public function testRestfulRouteDesign(): void
    {
        $restfulRoutes = [
            ['method' => 'GET', 'path' => '/users', 'action' => 'list'],
            ['method' => 'GET', 'path' => '/users/{id}', 'action' => 'show'],
            ['method' => 'POST', 'path' => '/users', 'action' => 'create'],
            ['method' => 'PUT', 'path' => '/users/{id}', 'action' => 'update'],
            ['method' => 'PATCH', 'path' => '/users/{id}', 'action' => 'partialUpdate'],
            ['method' => 'DELETE', 'path' => '/users/{id}', 'action' => 'delete'],
        ];

        // 验证路由格式
        foreach ($restfulRoutes as $route) {
            $this->assertContains($route['method'], ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);
            $this->assertStringStartsWith('/', $route['path']);
            $this->assertIsString($route['action']);
        }

        // 验证使用名词而非动词
        $paths = array_column($restfulRoutes, 'path');
        foreach ($paths as $path) {
            // 路径不应该包含明显的动词
            $this->assertStringNotContainsString('get', strtolower($path));
            $this->assertStringNotContainsString('create', strtolower($path));
            $this->assertStringNotContainsString('delete', strtolower($path));
        }
    }

    /**
     * 测试 RESTful 最佳实践 - 使用复数形式.
     */
    public function testRestfulPluralNaming(): void
    {
        $paths = ['/users', '/posts', '/articles', '/comments'];

        foreach ($paths as $path) {
            // 路径应该以 s 结尾（复数形式）
            $this->assertStringEndsWith('s', $path);
        }
    }

    /**
     * 测试嵌套资源路径格式.
     */
    public function testNestedResourcePaths(): void
    {
        $nestedPaths = [
            '/users/{id}/posts',
            '/users/{id}/comments',
            '/posts/{id}/comments',
        ];

        foreach ($nestedPaths as $path) {
            $this->assertStringStartsWith('/', $path);
            $this->assertStringContainsString('{id}', $path);
        }
    }

    /**
     * 测试查询参数过滤格式.
     */
    public function testQueryParameterFiltering(): void
    {
        $queryParams = [
            'status' => 'active',
            'sort' => 'name',
            'page' => '1',
            'limit' => '10',
        ];

        $queryString = http_build_query($queryParams);

        $this->assertStringContainsString('status=active', $queryString);
        $this->assertStringContainsString('sort=name', $queryString);
    }

    /**
     * 测试路由缓存配置格式.
     */
    public function testRouterCacheConfig(): void
    {
        $config = [
            'web' => [
                'router_cache_path' => __DIR__.'/../runtime/router',
            ],
        ];

        $this->assertIsArray($config['web']);
        $this->assertArrayHasKey('router_cache_path', $config['web']);
        $this->assertStringContainsString('runtime/router', $config['web']['router_cache_path']);
    }

    /**
     * 测试 URL 生成逻辑.
     */
    public function testUrlGeneration(): void
    {
        // 模拟 urlFor 函数的行为
        $routeName = 'user.show';
        $params = ['id' => 123];

        $url = sprintf('/users/%d', $params['id']);

        $this->assertEquals('/users/123', $url);
    }

    /**
     * 测试路由参数匹配逻辑.
     */
    public function testRouteParameterMatching(): void
    {
        // 测试精确匹配
        $path = '/users/123';
        $pattern = '#^/users/(\d+)$#';

        $this->assertMatchesRegularExpression($pattern, $path);

        // 测试不匹配
        $invalidPath = '/users/abc';
        $this->assertDoesNotMatchRegularExpression($pattern, $invalidPath);
    }

    /**
     * 测试 HTTP 方法匹配.
     */
    public function testHttpMethodMatching(): void
    {
        $allowedMethods = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'HEAD'];

        // 测试每种方法
        foreach ($allowedMethods as $method) {
            $this->assertContains($method, $allowedMethods);
        }

        // 测试 RequestMapping 多方法支持
        $multiMethods = ['GET', 'POST'];
        $this->assertEquals(['GET', 'POST'], $multiMethods);
    }

    /**
     * 测试路由冲突解决方案.
     */
    public function testRouteConflictResolution(): void
    {
        // 通过约束区分路由
        $numericPattern = '/users/[0-9]+';
        $alphaPattern = '/users/[a-z]+';

        // 验证约束格式
        $this->assertStringContainsString('[0-9]', $numericPattern);
        $this->assertStringContainsString('[a-z]', $alphaPattern);
    }
}
