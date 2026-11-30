# Web 模块测试

测试是确保 Web 应用质量的关键。Kuiper Web 模块与 PHPUnit 深度集成，提供简洁的测试工具和辅助方法。

## 测试基础

### 测试类结构

Web 测试类继承 `kuiper\TestCase` 基类：

```php
<?php
declare(strict_types=1);

namespace tests\web;

use kuiper\TestCase;
use PHPUnit\Framework\TestCase;

class UserControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 测试前准备工作
        // 例如：创建测试数据、设置测试环境
    }

    protected function tearDown(): void
    {
        // 测试后清理工作
        // 例如：删除测试数据、重置状态

        parent::tearDown();
    }
}
```

### 创建测试应用

创建用于测试的应用实例：

```php
<?php
declare(strict_types=1);

namespace tests\web;

use kuiper\runtime\Runtime;
use Psr\Container\ContainerInterface;

class WebTest extends TestCase
{
    private Runtime $runtime;

    protected function setUp(): void
    {
        parent::setUp();

        // v0.9 不再提供 Application：入口统一是 Runtime
        // （public/index.php 通过 vendor/autoload_runtime.php 返回容器中的 RequestHandler）
        $this->runtime = new Runtime([
            'project_dir' => dirname(__DIR__, 2),
            'env' => 'test',
        ]);
    }

    public function testApplicationCanBoot(): void
    {
        $container = $this->runtime->buildContainer();

        $this->assertInstanceOf(ContainerInterface::class, $container);
    }
}
```

## 模拟 HTTP 请求

### 创建请求对象

使用 `ServerRequestCreator` 创建模拟请求：

```php
<?php
declare(strict_types=1);

namespace tests\web;

use GuzzleHttp\Psr7\ServerRequest;
use kuiper\TestCase;

class RequestTest extends TestCase
{
    public function testCreateGetRequest(): ServerRequest
    {
        $request = new ServerRequest(
            'GET',           // HTTP 方法
            '/users',        // URI
            [],              // Headers
            null,            // Body
            '1.1',           // Protocol version
            $_SERVER         // Server params
        );

        $this->assertEquals('GET', $request->getMethod());
        $this->assertEquals('/users', $request->getUri()->getPath());

        return $request;
    }

    public function testCreatePostRequest(): void
    {
        $data = ['name' => 'John', 'email' => 'john@example.com'];

        $request = new ServerRequest(
            'POST',
            '/users',
            ['Content-Type' => 'application/json'],
            json_encode($data)
        );

        $parsedBody = json_decode((string) $request->getBody(), true);

        $this->assertEquals('John', $parsedBody['name']);
        $this->assertEquals('john@example.com', $parsedBody['email']);
    }

    public function testCreateRequestWithQueryParams(): void
    {
        $request = new ServerRequest(
            'GET',
            '/search?q=kuiper&page=1'
        );

        $queryParams = $request->getQueryParams();

        $this->assertEquals('kuiper', $queryParams['q']);
        $this->assertEquals('1', $queryParams['page']);
    }
}
```

### 使用请求工厂

创建辅助方法简化请求创建：

```php
<?php
declare(strict_types=1);

namespace tests\helpers;

use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Uri;

class RequestFactory
{
    public static function get(
        string $uri,
        array $queryParams = []
    ): ServerRequest {
        if (!empty($queryParams)) {
            $uri .= '?' . http_build_query($queryParams);
        }

        return new ServerRequest('GET', $uri);
    }

    public static function post(
        string $uri,
        array $data = []
    ): ServerRequest {
        return new ServerRequest(
            'POST',
            $uri,
            ['Content-Type' => 'application/json'],
            json_encode($data)
        );
    }

    public static function put(
        string $uri,
        array $data = []
    ): ServerRequest {
        return new ServerRequest(
            'PUT',
            $uri,
            ['Content-Type' => 'application/json'],
            json_encode($data)
        );
    }

    public static function delete(string $uri): ServerRequest
    {
        return new ServerRequest('DELETE', $uri);
    }

    public static function withAuth(
        ServerRequest $request,
        string $token
    ): ServerRequest {
        return $request->withHeader('Authorization', 'Bearer ' . $token);
    }
}
```

使用请求工厂：

```php
<?php
use tests\helpers\RequestFactory;

class UserControllerTest extends TestCase
{
    public function testListUsers(): void
    {
        $request = RequestFactory::get('/api/users', [
            'page' => 1,
            'limit' => 10,
        ]);

        // 使用请求进行测试
        $response = $this->app->handle($request);

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testCreateUser(): void
    {
        $request = RequestFactory::post('/api/users', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password123',
        ]);

        $response = $this->app->handle($request);

        $this->assertEquals(201, $response->getStatusCode());
    }
}
```

## 测试控制器

### 基本控制器测试

```php
<?php
declare(strict_types=1);

namespace tests\web\controller;

use kuiper\TestCase;
use Psr\Container\ContainerInterface;
use tests\helpers\RequestFactory;

class UserControllerTest extends TestCase
{
    private ContainerInterface $container;

    protected function setUp(): void
    {
        parent::setUp();

        $this->container = $this->getContainer();
    }

    public function testListUsersReturnsOk(): void
    {
        // 1. 创建模拟请求
        $request = RequestFactory::get('/api/users');

        // 2. 获取控制器实例
        $controller = $this->container->get(\App\controller\UserController::class);

        // 3. 调用控制器方法
        $response = $controller->index($request);

        // 4. 断言响应
        $this->assertIsArray($response);
        $this->assertArrayHasKey('data', $response);
        $this->assertArrayHasKey('meta', $response);
    }

    public function testShowUserReturnsUser(): void
    {
        $controller = $this->container->get(\App\controller\UserController::class);

        $response = $controller->show(1);

        $this->assertIsArray($response);
        $this->assertEquals(1, $response['id']);
    }

    public function testShowNonExistentUserReturnsNotFound(): void
    {
        $controller = $this->container->get(\App\controller\UserController::class);

        $response = $controller->show(999);

        $this->assertEquals(404, $response[1] ?? 200);
    }
}
```

### 使用 Mock 对象

使用 PHPUnit 的 Mock 功能隔离测试：

```php
<?php
declare(strict_types=1);

namespace tests\web\controller;

use kuiper\TestCase;
use App\service\UserService;
use App\controller\UserController;

class UserControllerMockTest extends TestCase
{
    public function testIndexReturnsUsersFromService(): void
    {
        // 1. 创建 mock 服务
        $userService = $this->createMock(UserService::class);

        // 2. 设置 mock 期望
        $userService->expects($this->once())
            ->method('findAll')
            ->willReturn([
                ['id' => 1, 'name' => 'Alice'],
                ['id' => 2, 'name' => 'Bob'],
            ]);

        // 3. 创建控制器并注入 mock 服务
        $controller = new UserController($userService);

        // 4. 调用控制器方法
        $result = $controller->index();

        // 5. 断言结果
        $this->assertCount(2, $result);
        $this->assertEquals('Alice', $result[0]['name']);
    }

    public function testShowReturnsUserFromService(): void
    {
        $userService = $this->createMock(UserService::class);

        $userService->expects($this->once())
            ->method('find')
            ->with(1)
            ->willReturn(['id' => 1, 'name' => 'Alice']);

        $controller = new UserController($userService);

        $result = $controller->show(1);

        $this->assertEquals(1, $result['id']);
        $this->assertEquals('Alice', $result['name']);
    }

    public function testCreateWithInvalidDataReturnsErrors(): void
    {
        $userService = $this->createMock(UserService::class);

        // create 方法不应该被调用
        $userService->expects($this->never())
            ->method('create');

        $validator = $this->createMock(ValidatorService::class);

        // 验证应该失败
        $validator->expects($this->once())
            ->method('validate')
            ->willReturn(['name' => 'Name is required']);

        $controller = new UserController($userService, $validator);

        $request = RequestFactory::post('/api/users', []);

        $response = $controller->create($request);

        $this->assertEquals(422, $response[1] ?? 200);
    }
}
```

## 测试中间件

### 测试中间件行为

```php
<?php
declare(strict_types=1);

namespace tests\web\middleware;

use kuiper\TestCase;
use App\middleware\AuthenticationMiddleware;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Server\RequestHandlerInterface;

class AuthenticationMiddlewareTest extends TestCase
{
    public function testValidTokenPassesThrough(): void
    {
        // 1. 创建中间件实例
        $middleware = new AuthenticationMiddleware($this->createTokenValidator());

        // 2. 创建带有有效 token 的请求
        $request = new ServerRequest('GET', '/api/protected')
            ->withHeader('Authorization', 'Bearer valid-token');

        // 3. 创建 mock 请求处理器
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())
            ->method('handle')
            ->with($request)
            ->willReturn(new Response(200));

        // 4. 执行中间件
        $response = $middleware->process($request, $handler);

        // 5. 断言响应
        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testInvalidTokenReturnsUnauthorized(): void
    {
        $middleware = new AuthenticationMiddleware($this->createTokenValidator());

        $request = new ServerRequest('GET', '/api/protected')
            ->withHeader('Authorization', 'Bearer invalid-token');

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->never())
            ->method('handle');

        $response = $middleware->process($request, $handler);

        $this->assertEquals(401, $response->getStatusCode());
    }

    public function testMissingTokenReturnsUnauthorized(): void
    {
        $middleware = new AuthenticationMiddleware($this->createTokenValidator());

        $request = new ServerRequest('GET', '/api/protected');

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->never())
            ->method('handle');

        $response = $middleware->process($request, $handler);

        $this->assertEquals(401, $response->getStatusCode());
    }

    private function createTokenValidator(): TokenValidatorInterface
    {
        $validator = $this->createMock(TokenValidatorInterface::class);
        $validator->method('isValid')
            ->willReturnCallback(fn($token) => $token === 'valid-token');
        return $validator;
    }
}
```

## 测试异常处理

### 测试错误处理器

```php
<?php
declare(strict_types=1);

namespace tests\web\exception;

use kuiper\TestCase;
use App\exception\UserNotFoundException;
use App\controller\UserController;
use tests\helpers\RequestFactory;

class ExceptionHandlingTest extends TestCase
{
    public function testUserNotFoundExceptionReturns404(): void
    {
        $controller = $this->getContainer()->get(UserController::class);

        // 触发异常
        $response = $controller->show(999);

        // 验证错误响应
        $this->assertEquals(404, $response[1] ?? 200);
        $this->assertArrayHasKey('error', $response[0]);
    }

    public function testValidationExceptionReturns422(): void
    {
        $controller = $this->getContainer()->get(UserController::class);

        $request = RequestFactory::post('/api/users', [
            'email' => 'invalid-email',  // 缺少 name 和 password
        ]);

        $response = $controller->create($request);

        $this->assertEquals(422, $response[1] ?? 200);
        $this->assertArrayHasKey('errors', $response[0]);
    }

    public function testUnexpectedExceptionReturns500(): void
    {
        $userService = $this->createMock(UserService::class);
        $userService->method('find')
            ->will($this->throwException(new \Exception('Database error')));

        $controller = new UserController($userService);

        $response = $controller->show(1);

        $this->assertEquals(500, $response[1] ?? 200);
    }
}
```

## 测试视图渲染

### 测试视图输出

```php
<?php
declare(strict_types=1);

namespace tests\web\view;

use kuiper\TestCase;
use kuiper\web\view\PhpView;

class ViewTest extends TestCase
{
    public function testPhpViewRendersTemplate(): void
    {
        // 1. 创建视图实例
        $view = new PhpView(
            __DIR__ . '/../../fixtures/views',
            '.php',
            false,
            true
        );

        // 2. 渲染模板
        $output = $view->render('test', [
            'title' => 'Test Page',
            'content' => 'Test Content',
        ]);

        // 3. 断言输出
        $this->assertStringContainsString('Test Page', $output);
        $this->assertStringContainsString('Test Content', $output);
    }

    public function testTwigViewRendersTemplate(): void
    {
        $loader = new \Twig\Loader\FilesystemLoader(
            __DIR__ . '/../../fixtures/views'
        );
        $twig = new \Twig\Environment($loader);

        $view = new \kuiper\web\view\TwigView($twig, '.html');

        $output = $view->render('test', [
            'title' => 'Test Page',
            'content' => 'Test Content',
        ]);

        $this->assertStringContainsString('Test Page', $output);
        $this->assertStringContainsString('Test Content', $output);
    }
}
```

## 完整的测试示例

下面是一个完整的用户控制器测试示例：

```php
<?php
declare(strict_types=1);

namespace tests\web\controller;

use kuiper\TestCase;
use App\controller\UserController;
use App\service\UserService;
use App\service\ValidatorService;
use App\exception\UserNotFoundException;
use App\exception\ValidationException;
use tests\helpers\RequestFactory;
use GuzzleHttp\Psr7\ServerRequest;

class UserControllerCompleteTest extends TestCase
{
    private UserController $controller;
    private UserService $userService;
    private ValidatorService $validator;

    protected function setUp(): void
    {
        parent::setUp();

        // 获取真实的容器实例
        $container = $this->getContainer();

        // 使用 mock 服务隔离测试
        $this->userService = $this->createMock(UserService::class);
        $this->validator = $this->createMock(ValidatorService::class);

        $this->controller = new UserController(
            $this->userService,
            $this->validator
        );
    }

    /**
     * 测试：列出用户成功
     */
    public function testIndexReturnsUserList(): void
    {
        // 准备测试数据
        $expectedUsers = [
            ['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com'],
            ['id' => 2, 'name' => 'Bob', 'email' => 'bob@example.com'],
        ];

        // 设置 mock 期望
        $this->userService->expects($this->once())
            ->method('paginate')
            ->with(1, 10, '')
            ->willReturn([
                'items' => $expectedUsers,
                'total' => 2,
            ]);

        // 执行测试
        $request = RequestFactory::get('/api/users');
        $response = $this->controller->index($request);

        // 断言结果
        $this->assertEquals($expectedUsers, $response['data']);
        $this->assertEquals(2, $response['meta']['total']);
    }

    /**
     * 测试：显示存在的用户
     */
    public function testShowReturnsUserWhenExists(): void
    {
        $expectedUser = [
            'id' => 1,
            'name' => 'Alice',
            'email' => 'alice@example.com',
        ];

        $this->userService->expects($this->once())
            ->method('find')
            ->with(1)
            ->willReturn($expectedUser);

        $response = $this->controller->show(1);

        $this->assertEquals($expectedUser, $response);
    }

    /**
     * 测试：显示不存在的用户返回 404
     */
    public function testShowReturns404WhenUserNotExists(): void
    {
        $this->userService->expects($this->once())
            ->method('find')
            ->with(999)
            ->willReturn(null);

        $response = $this->controller->show(999);

        $this->assertEquals(['error' => 'User not found'], $response[0]);
        $this->assertEquals(404, $response[1]);
    }

    /**
     * 测试：创建用户成功
     */
    public function testCreateReturnsUserWhenValid(): void
    {
        $userData = [
            'name' => 'Charlie',
            'email' => 'charlie@example.com',
            'password' => 'password123',
        ];

        $createdUser = [
            'id' => 3,
            'name' => 'Charlie',
            'email' => 'charlie@example.com',
        ];

        $this->validator->expects($this->once())
            ->method('validate')
            ->with($userData, $this->anything())
            ->willReturn([]);

        $this->userService->expects($this->once())
            ->method('create')
            ->with($userData)
            ->willReturn($createdUser);

        $request = RequestFactory::post('/api/users', $userData);
        $response = $this->controller->create($request);

        $this->assertEquals($createdUser, $response);
        $this->assertEquals(201, $response[1] ?? 200);
    }

    /**
     * 测试：创建用户时验证失败返回 422
     */
    public function testCreateReturns422WhenValidationFails(): void
    {
        $invalidData = [
            'email' => 'invalid-email',
        ];

        $errors = [
            'name' => 'Name is required',
            'password' => 'Password is required',
        ];

        $this->validator->expects($this->once())
            ->method('validate')
            ->willReturn($errors);

        // create 方法不应该被调用
        $this->userService->expects($this->never())
            ->method('create');

        $request = RequestFactory::post('/api/users', $invalidData);
        $response = $this->controller->create($request);

        $this->assertEquals(['errors' => $errors], $response[0]);
        $this->assertEquals(422, $response[1]);
    }

    /**
     * 测试：更新用户成功
     */
    public function testUpdateReturnsUserWhenValid(): void
    {
        $existingUser = [
            'id' => 1,
            'name' => 'Alice',
            'email' => 'alice@example.com',
        ];

        $updateData = ['name' => 'Alice Updated'];

        $updatedUser = [
            'id' => 1,
            'name' => 'Alice Updated',
            'email' => 'alice@example.com',
        ];

        $this->userService->expects($this->once())
            ->method('find')
            ->with(1)
            ->willReturn($existingUser);

        $this->validator->expects($this->once())
            ->method('validate')
            ->willReturn([]);

        $this->userService->expects($this->once())
            ->method('update')
            ->with($existingUser, $updateData)
            ->willReturn($updatedUser);

        $request = RequestFactory::put('/api/users/1', $updateData);
        $response = $this->controller->update(1, $request);

        $this->assertEquals($updatedUser, $response);
    }

    /**
     * 测试：删除用户成功
     */
    public function testDeleteReturnsTrueWhenUserExists(): void
    {
        $this->userService->expects($this->once())
            ->method('delete')
            ->with(1)
            ->willReturn(true);

        $response = $this->controller->delete(1);

        $this->assertEquals(['deleted' => true], $response);
    }

    /**
     * 测试：删除不存在的用户返回 404
     */
    public function testDeleteReturns404WhenUserNotExists(): void
    {
        $this->userService->expects($this->once())
            ->method('delete')
            ->with(999)
            ->willReturn(false);

        $response = $this->controller->delete(999);

        $this->assertEquals(['error' => 'User not found'], $response[0]);
        $this->assertEquals(404, $response[1]);
    }
}
```

## 测试最佳实践

### 1. 保持测试独立

```php
<?php
// ✅ 好的做法：每个测试独立
public function testCreateUser(): void
{
    $this->userService = $this->createMock(UserService::class);
    // 设置特定的测试条件
}

public function testUpdateUser(): void
{
    $this->userService = $this->createMock(UserService::class);
    // 设置不同的测试条件
}

// ❌ 不好的做法：测试相互依赖
private ?User $testUser = null;

public function test1(): void
{
    $this->testUser = $this->createUser();
}

public function test2(): void
{
    $this->updateUser($this->testUser);  // 依赖 test1
}
```

### 2. 使用描述性测试名称

```php
<?php
// ✅ 好的做法：描述性名称
public function testIndexReturnsEmptyArrayWhenNoUsers(): void
{
    // ...
}

public function testShowReturns404WhenUserNotExists(): void
{
    // ...
}

// ❌ 不好的做法：模糊的名称
public function test1(): void
{
    // ...
}

public function test2(): void
{
    // ...
}
```

### 3. 遵循 AAA 模式

```php
<?php
// ✅ 好的做法：Arrange-Act-Assert
public function testCreateUser(): void
{
    // Arrange（准备）
    $userData = ['name' => 'Test', 'email' => 'test@example.com'];
    $this->userService->method('create')->willReturn($expectedUser);

    // Act（执行）
    $response = $this->controller->create($userData);

    // Assert（断言）
    $this->assertEquals($expectedUser, $response);
}

// ❌ 不好的做法：混合 AAA
public function testCreateUser(): void
{
    $userData = ['name' => 'Test'];
    $response = $this->controller->create($userData);
    $expectedUser = ['id' => 1, 'name' => 'Test'];  // 在执行后准备
    $this->assertEquals($expectedUser, $response);
}
```

### 4. 使用数据提供器

```php
<?php
/**
     * @dataProvider userValidationProvider
     */
public function testCreateValidatesUserData(array $data, array $expectedErrors): void
{
    $this->validator->method('validate')
        ->willReturn($expectedErrors);

    $request = RequestFactory::post('/api/users', $data);
    $response = $this->controller->create($request);

    $this->assertEquals(['errors' => $expectedErrors], $response[0]);
    $this->assertEquals(422, $response[1]);
}

public static function userValidationProvider(): array
{
    return [
        '缺少 name' => [
            ['email' => 'test@example.com'],  // 输入数据
            ['name' => 'Name is required'],  // 期望错误
        ],
        '无效邮箱' => [
            ['name' => 'Test', 'email' => 'invalid'],
            ['email' => 'Email is invalid'],
        ],
        '缺少密码' => [
            ['name' => 'Test', 'email' => 'test@example.com'],
            ['password' => 'Password is required'],
        ],
    ];
}
```

## 运行测试

### 运行所有 Web 测试

```bash
# 运行 tests/web/ 目录下的所有测试
./vendor/bin/phpunit tests/web/
```

### 运行单个测试文件

```bash
# 运行特定测试文件
./vendor/bin/phpunit tests/web/controller/UserControllerTest.php
```

### 运行单个测试方法

```bash
# 运行特定测试方法
./vendor/bin/phpunit --filter testShowReturnsUserWhenExists tests/web/controller/UserControllerTest.php
```

### 生成测试覆盖率报告

```bash
# 生成 HTML 覆盖率报告
./vendor/bin/phpunit --coverage-html coverage tests/web/
```

## 下一步

- 学习[控制器](controller.md)以深入理解控制器模式
- 查看[中间件](middleware.md)以了解横切关注点
- 了解[错误处理](error-handling.md)以处理异常情况
