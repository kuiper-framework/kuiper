# Web 模块测试

测试是确保 Web 应用质量的关键。Kuiper Web 模块的测试基于 PHPUnit，
端到端测试通过容器装配后把请求交给 `RequestHandlerInterface` 处理。

## 测试基础

### 测试类结构

测试类直接继承 `\PHPUnit\Framework\TestCase`。仓库根目录的 `tests/TestCase.php`
（`kuiper\TestCase`）只是 PHPUnit 基类的空壳：

```php
<?php
// tests/TestCase.php —— 空基类，没有 getContainer() 之类的辅助方法
declare(strict_types=1);

namespace kuiper;

use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
}
```

::: warning 不要同时导入两个 TestCase
`use kuiper\TestCase;` 和 `use PHPUnit\Framework\TestCase;` 会因为同名导入直接 fatal。
示例统一只导入 PHPUnit 的，或者直接写全限定名。
:::

```php
<?php
declare(strict_types=1);

namespace tests\web;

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

端到端测试用 `ContainerBuilder` 装配容器（`kuiper\web\WebConfiguration` + `kuiper\logger\LoggerConfiguration`），
再从容器取出 `RequestHandlerInterface` 处理请求：

```php
<?php
declare(strict_types=1);

namespace tests\integration;

use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\logger\LoggerConfiguration;
use kuiper\web\WebConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class ApplicationTest extends TestCase
{
    private ContainerInterface $container;

    protected function setUp(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'web-test',
                'base_path' => dirname(__DIR__, 2),
                // 日志写到临时目录，避免测试污染项目的 logs/
                'logging' => [
                    'path' => sys_get_temp_dir() . '/web-test-logs',
                ],
                'web' => [
                    'view' => [
                        'engine' => 'php',
                    ],
                ],
            ],
        ]);
        $classLoader = require __DIR__ . '/../../vendor/autoload.php';
        $builder = new ContainerBuilder($classLoader, $config);
        // 扫描控制器所在命名空间
        $builder->componentScan(['App\\controller']);
        $builder->addConfiguration(new LoggerConfiguration());
        $builder->addConfiguration(new WebConfiguration());
        $this->container = $builder->build();
        // 与 Runtime 一致：解析配置里的 {application.xxx} 占位符
        $config->replacePlaceholder();
    }

    public function testContainerCanBoot(): void
    {
        $this->assertInstanceOf(ContainerInterface::class, $this->container);
    }
}
```

也可以走 `kuiper\runtime\Runtime`（入口和 `public/index.php` 一致）：

```php
<?php
declare(strict_types=1);

namespace tests\integration;

use kuiper\runtime\Runtime;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class RuntimeTest extends TestCase
{
    public function testApplicationCanBoot(): void
    {
        // v0.9 不再提供 Application：入口统一是 Runtime
        // （public/index.php 通过 vendor/autoload_runtime.php 返回容器中的 RequestHandler）
        $runtime = new Runtime([
            'project_dir' => dirname(__DIR__, 2),
        ]);
        $container = $runtime->buildContainer();

        $this->assertInstanceOf(ContainerInterface::class, $container);
    }
}
```

## 模拟 HTTP 请求

### 创建请求对象

端到端测试推荐用 Slim 的 `ServerRequestFactory` 创建请求——Slim 的
`ServerRequest::getQueryParams()` 会从 URI 的查询字符串解析参数：

```php
<?php
declare(strict_types=1);

namespace tests\web;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

class RequestTest extends TestCase
{
    public function testCreateGetRequest(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/users');

        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('/users', $request->getUri()->getPath());
    }

    public function testCreateRequestWithQueryParams(): void
    {
        // Slim 的请求会从 URI 解析查询参数
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/search?q=kuiper&page=1');

        $queryParams = $request->getQueryParams();

        $this->assertSame('kuiper', $queryParams['q']);
        $this->assertSame('1', $queryParams['page']);
    }

    public function testCreatePostRequest(): void
    {
        $data = ['name' => 'John', 'email' => 'john@example.com'];

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/users')
            ->withHeader('Content-Type', 'application/json')
            ->withParsedBody($data);

        $parsedBody = $request->getParsedBody();

        $this->assertSame('John', $parsedBody['name']);
        $this->assertSame('john@example.com', $parsedBody['email']);
    }
}
```

::: warning Guzzle PSR-7 的查询参数不会自动解析
如果用 `GuzzleHttp\Psr7\ServerRequest`，构造时传入的 URI 查询字符串**不会**解析进
`getQueryParams()`，需要手动 `withQueryParams()`。
:::

```php
<?php
declare(strict_types=1);

namespace tests\web;

use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

class GuzzleRequestTest extends TestCase
{
    public function testQueryParamsNeedManualParsing(): void
    {
        $request = new ServerRequest('GET', '/search?q=kuiper');

        // Guzzle 构造后 getQueryParams() 为空数组
        $this->assertSame([], $request->getQueryParams());

        // 需要手动设置
        $request = $request->withQueryParams(['q' => 'kuiper']);

        $this->assertSame('kuiper', $request->getQueryParams()['q']);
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

class RequestFactory
{
    public static function get(
        string $uri,
        array $queryParams = []
    ): ServerRequest {
        $request = new ServerRequest('GET', $uri);

        // Guzzle 不会解析 URI 里的查询字符串，必须显式 withQueryParams
        if (!empty($queryParams)) {
            $request = $request->withQueryParams($queryParams);
        }

        return $request;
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

::: tip 端到端发请求
请求对象创建好后，交给容器的 `RequestHandlerInterface` 处理，见下一节。
:::

## 测试控制器

### 端到端测试（推荐）

把请求交给应用入口 `RequestHandlerInterface`，断言响应状态码和响应体：

```php
<?php
declare(strict_types=1);

namespace tests\integration;

use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\logger\LoggerConfiguration;
use kuiper\web\WebConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

class UserControllerTest extends TestCase
{
    private RequestHandlerInterface $handler;

    protected function setUp(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'web-test',
                'base_path' => dirname(__DIR__, 2),
                'logging' => [
                    'path' => sys_get_temp_dir() . '/web-test-logs',
                ],
                'web' => [
                    'view' => [
                        'engine' => 'php',
                    ],
                ],
            ],
        ]);
        $classLoader = require __DIR__ . '/../../vendor/autoload.php';
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->componentScan(['App\\controller']);
        $builder->addConfiguration(new LoggerConfiguration());
        $builder->addConfiguration(new WebConfiguration());
        $container = $builder->build();
        $config->replacePlaceholder();

        $this->handler = $container->get(RequestHandlerInterface::class);
    }

    public function testListUsersReturnsOk(): void
    {
        $response = $this->handler->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/api/users')
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testShowNonExistentUserReturnsNotFound(): void
    {
        $response = $this->handler->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/api/users/999')
        );

        $this->assertSame(404, $response->getStatusCode());
    }
}
```

### 使用 Mock 对象做单元测试

使用 PHPUnit 的 Mock 功能隔离测试。控制器继承 `AbstractController` 时，
调用动作方法前要先 `withRequest()` / `withResponse()` 设置请求和响应：

```php
<?php
declare(strict_types=1);

namespace tests\web\controller;

use App\controller\UserController;
use App\service\UserService;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

class UserControllerMockTest extends TestCase
{
    public function testShowReturnsUserJson(): void
    {
        $userService = $this->createMock(UserService::class);

        $userService->expects($this->once())
            ->method('find')
            ->with(1)
            ->willReturn(['id' => 1, 'name' => 'Alice']);

        $controller = (new UserController($userService))
            ->withRequest((new ServerRequestFactory())->createServerRequest('GET', '/users/1'))
            ->withResponse(new Response());

        $response = $controller->show(1);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Alice', (string) $response->getBody());
    }
}
```

## 测试中间件

### 测试中间件行为

```php
<?php
declare(strict_types=1);

namespace tests\web\middleware;

use App\middleware\AuthenticationMiddleware;
use App\security\TokenValidatorInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;

class AuthenticationMiddlewareTest extends TestCase
{
    public function testValidTokenPassesThrough(): void
    {
        // 1. 创建中间件实例
        $middleware = new AuthenticationMiddleware($this->createTokenValidator());

        // 2. 创建带有有效 token 的请求
        $request = (new ServerRequest('GET', '/api/protected'))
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

        $request = (new ServerRequest('GET', '/api/protected'))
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
            ->willReturnCallback(fn (string $token): bool => $token === 'valid-token');

        return $validator;
    }
}
```

## 测试异常处理

### 测试错误处理器

错误处理器是一个可调用对象，直接调用 `__invoke()` 即可单元测试：

```php
<?php
declare(strict_types=1);

namespace tests\web\handler;

use App\exception\ValidationException;
use App\handler\ApiErrorHandler;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\ResponseFactory as SlimResponseFactory;

class ApiErrorHandlerTest extends TestCase
{
    public function testValidationExceptionReturns422(): void
    {
        $handler = new ApiErrorHandler($this->createResponseFactory());

        $response = $handler(
            (new ServerRequestFactory())->createServerRequest('POST', '/api/users'),
            new ValidationException(['name' => 'Name is required']),
            false,
            true,
            true
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('validation_error', (string) $response->getBody());
    }

    private function createResponseFactory(): ResponseFactoryInterface
    {
        return new SlimResponseFactory();
    }
}
```

### 端到端验证错误响应

也可以通过 `RequestHandlerInterface` 触发异常，验证错误处理中间件的最终响应：

```php
<?php
declare(strict_types=1);

namespace tests\integration;

use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\logger\LoggerConfiguration;
use kuiper\web\WebConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

class ErrorHandlingTest extends TestCase
{
    private RequestHandlerInterface $handler;

    protected function setUp(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'web-test',
                'base_path' => dirname(__DIR__, 2),
                'logging' => [
                    'path' => sys_get_temp_dir() . '/web-test-logs',
                ],
                'web' => [
                    'view' => [
                        'engine' => 'php',
                    ],
                ],
            ],
        ]);
        $classLoader = require __DIR__ . '/../../vendor/autoload.php';
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->componentScan(['App\\controller']);
        $builder->addConfiguration(new LoggerConfiguration());
        $builder->addConfiguration(new WebConfiguration());
        $config->replacePlaceholder();

        $this->handler = $builder->build()->get(RequestHandlerInterface::class);
    }

    public function testNotFoundReturns404(): void
    {
        $response = $this->handler->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/no-such-route')
        );

        $this->assertSame(404, $response->getStatusCode());
    }
}
```

## 测试视图渲染

### 测试视图输出

`PhpView` / `TwigView` 都可以直接实例化做单元测试：

```php
<?php
declare(strict_types=1);

namespace tests\web\view;

use kuiper\web\view\PhpView;
use PHPUnit\Framework\TestCase;

class ViewTest extends TestCase
{
    private string $viewDir;

    protected function setUp(): void
    {
        // 准备临时模板目录和模板文件
        $this->viewDir = sys_get_temp_dir() . '/kuiper-view-test-' . uniqid();
        mkdir($this->viewDir, 0777, true);
        file_put_contents(
            $this->viewDir . '/test.php',
            '<h1><?= $__helpers::e($title) ?></h1><p><?= $__helpers::e($content) ?></p>'
        );
    }

    protected function tearDown(): void
    {
        unlink($this->viewDir . '/test.php');
        rmdir($this->viewDir);
    }

    public function testPhpViewRendersTemplate(): void
    {
        // 1. 创建视图实例
        $view = new PhpView($this->viewDir, '.php');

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
        file_put_contents($this->viewDir . '/test.html', '<h1>{{ title }}</h1>');

        $loader = new \Twig\Loader\FilesystemLoader($this->viewDir);
        $twig = new \Twig\Environment($loader);

        $view = new \kuiper\web\view\TwigView($twig);

        $output = $view->render('test.html', ['title' => 'Test Page']);

        $this->assertStringContainsString('Test Page', $output);
    }
}
```

## 完整的测试示例

下面是一个完整的端到端测试：装配容器、创建请求、断言响应
（对应 `tests/integration/web/ViewAwareControllerTest.php` 的写法）：

```php
<?php
declare(strict_types=1);

namespace tests\integration;

use App\controller\HelloController;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\logger\LoggerConfiguration;
use kuiper\web\WebConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

class HelloControllerTest extends TestCase
{
    private string $tmpDir;

    private ContainerInterface $container;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/kuiper-hello-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir . '/views', 0777, true);
        file_put_contents($this->tmpDir . '/views/hello.php', 'Hello, <?= $__helpers::e($name) ?>');

        $config = Config::create([
            'application' => [
                'name' => 'hello-test',
                'base_path' => $this->tmpDir,
                'logging' => [
                    'path' => $this->tmpDir . '/logs',
                ],
                'web' => [
                    'view' => [
                        'engine' => 'php',
                        'path' => $this->tmpDir . '/views',
                    ],
                ],
            ],
        ]);
        $classLoader = require __DIR__ . '/../../vendor/autoload.php';
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->componentScan(['App\\controller']);
        $builder->addConfiguration(new LoggerConfiguration());
        $builder->addConfiguration(new WebConfiguration());
        $this->container = $builder->build();
        $config->replacePlaceholder();
    }

    protected function tearDown(): void
    {
        unlink($this->tmpDir . '/views/hello.php');
        @rmdir($this->tmpDir . '/views');
        @rmdir($this->tmpDir . '/logs');
        @rmdir($this->tmpDir);
    }

    public function testControllerIsViewAware(): void
    {
        $controller = $this->container->get(HelloController::class);

        $this->assertInstanceOf(HelloController::class, $controller);
    }

    public function testHelloControllerRendersTemplate(): void
    {
        $response = $this->container->get(RequestHandlerInterface::class)->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/hello')
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Hello, World', (string) $response->getBody());
    }
}
```

对应的控制器（`src/controller/HelloController.php`）：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use kuiper\web\view\ViewAwareInterface;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class HelloController extends AbstractController implements ViewAwareInterface
{
    use ControllerTrait;

    #[GetMapping('/hello')]
    public function index(): ResponseInterface
    {
        return $this->render('hello.php', ['name' => 'World']);
    }
}
```

## 测试最佳实践

### 1. 保持测试独立

```php
<?php
declare(strict_types=1);

use App\service\UserService;
use PHPUnit\Framework\TestCase;

// ✅ 好的做法：每个测试独立
final class CreateUserTest extends TestCase
{
    public function testCreateUser(): void
    {
        $userService = $this->createMock(UserService::class);
        // 设置特定的测试条件
    }
}

final class UpdateUserTest extends TestCase
{
    public function testUpdateUser(): void
    {
        $userService = $this->createMock(UserService::class);
        // 设置不同的测试条件
    }
}

// ❌ 不好的做法：测试相互依赖
final class OrderTest extends TestCase
{
    private ?array $testUser = null;

    public function test1(): void
    {
        $this->testUser = $this->createUser();
    }

    public function test2(): void
    {
        $this->updateUser($this->testUser);  // 依赖 test1
    }

    private function createUser(): array
    {
        return [];
    }

    private function updateUser(?array $user): void
    {
    }
}
```

### 2. 使用描述性测试名称

```php
<?php
declare(strict_types=1);

namespace tests\web\controller;

use PHPUnit\Framework\TestCase;

final class UserListTest extends TestCase
{
    // ✅ 好的做法：描述性名称
    public function testIndexReturnsEmptyArrayWhenNoUsers(): void
    {
        // ...
    }

    public function testShowReturns404WhenUserNotExists(): void
    {
        // ...
    }
}

final class BadlyNamedTest extends TestCase
{
    // ❌ 不好的做法：模糊的名称
    public function test1(): void
    {
        // ...
    }

    public function test2(): void
    {
        // ...
    }
}
```

### 3. 遵循 AAA 模式

```php
<?php
declare(strict_types=1);

namespace tests\web\controller;

use App\controller\UserController;
use App\service\UserService;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class ShowUserControllerTest extends TestCase
{
    // ✅ 好的做法：Arrange-Act-Assert
    public function testShowReturnsUser(): void
    {
        // Arrange（准备）
        $userService = $this->createMock(UserService::class);
        $userService->method('find')
            ->with(1)
            ->willReturn(['id' => 1, 'name' => 'Alice']);

        $controller = (new UserController($userService))
            ->withRequest((new ServerRequestFactory())->createServerRequest('GET', '/users/1'))
            ->withResponse(new Response());

        // Act（执行）
        $response = $controller->show(1);

        // Assert（断言）
        $this->assertStringContainsString('Alice', (string) $response->getBody());
    }

    // ❌ 不好的做法：混合 AAA
    public function testShowUserMixedAAA(): void
    {
        $userService = $this->createMock(UserService::class);
        $controller = (new UserController($userService))
            ->withRequest((new ServerRequestFactory())->createServerRequest('GET', '/users/1'))
            ->withResponse(new Response());

        $response = $controller->show(1);
        $expected = '{"success":true,"data":{"id":1,"name":"Test"}}';  // 在执行后才准备期望值

        $this->assertSame($expected, (string) $response->getBody());
    }
}
```

### 4. 使用数据提供器

```php
<?php
declare(strict_types=1);

namespace tests\web\handler;

use App\exception\ValidationException;
use App\handler\ApiErrorHandler;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\ResponseFactory;

final class ApiErrorHandlerValidationTest extends TestCase
{
    /**
     * @dataProvider userValidationProvider
     */
    public function testApiErrorHandlerReturns422ForInvalidData(array $errors): void
    {
        $handler = new ApiErrorHandler(new ResponseFactory());
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/users');

        $response = $handler($request, new ValidationException($errors), false, true, true);

        $this->assertSame(422, $response->getStatusCode());
        $body = (string) $response->getBody();
        foreach ($errors as $message) {
            $this->assertStringContainsString($message, $body);
        }
    }

    public static function userValidationProvider(): array
    {
        return [
            '缺少 name' => [
                ['name' => 'Name is required'],  // 期望错误
            ],
            '无效邮箱' => [
                ['email' => 'Email is invalid'],
            ],
            '缺少密码' => [
                ['password' => 'Password is required'],
            ],
        ];
    }
}
```

## 运行测试

### 运行所有 Web 测试

本仓库的 Web 测试在 `web/tests/` 与 `tests/integration/web/` 两个目录（没有 `tests/web/` 目录）：

```bash
# 运行 web/tests/ 目录下的所有测试
./vendor/bin/phpunit web/tests

# 运行集成测试套件
./vendor/bin/phpunit --testsuite integration
```

### 运行单个测试文件

```bash
# 运行特定测试文件
./vendor/bin/phpunit web/tests/AttributeProcessorTest.php
./vendor/bin/phpunit tests/integration/web/ViewAwareControllerTest.php
```

### 运行单个测试方法

```bash
# 运行特定测试方法
./vendor/bin/phpunit --filter testControllerRendersTemplateThroughWebHandler \
    tests/integration/web/ViewAwareControllerTest.php
```

### 生成测试覆盖率报告

```bash
# 生成 HTML 覆盖率报告
./vendor/bin/phpunit --coverage-html coverage web/tests
```

## 下一步

- 学习[控制器](controller.md)以深入理解控制器模式
- 查看[中间件](middleware.md)以了解横切关注点
- 了解[错误处理](error-handling.md)以处理异常情况
