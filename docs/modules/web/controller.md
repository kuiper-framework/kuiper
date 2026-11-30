# 控制器

控制器是处理 HTTP 请求并生成响应的核心组件。Kuiper Web 模块提供灵活的控制器基类和依赖注入集成。

## 控制器定义

### 基本控制器

使用 `#[Controller]` 属性定义控制器（已继承 `#[Component]`）：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]  // 标记为 Web 控制器
class HomeController
{
    #[GetMapping("/")]
    public function index(): string
    {
        return "Welcome to Kuiper!";
    }

    #[GetMapping("/about")]
    public function about(): array
    {
        return [
            'name' => 'Kuiper Framework',
            'version' => '1.0.0',
        ];
    }
}
```

### 控制器属性

控制器类必须使用以下属性：

| 属性 | 作用 | 必需 |
|------|------|------|
| `#[Controller]` | 标记为 Web 控制器（已继承 Component） | 是 |

::: tip 提示
`#[Controller]` 已继承自 `#[Component]`，因此只需使用 `#[Controller]` 即可同时完成控制器标记和容器注册。
:::

## 控制器基类

### ControllerInterface

控制器可以实现 `ControllerInterface` 接口：

```php
<?php
namespace kuiper\web\controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

interface ControllerInterface
{
    /**
     * 初始化控制器
     * 如果返回 ResponseInterface，则停止执行并返回响应
     */
    public function initialize(): ?ResponseInterface;

    /**
     * 设置请求对象
     */
    public function withRequest(ServerRequestInterface $request): static;

    /**
     * 设置响应对象
     */
    public function withResponse(ResponseInterface $response): static;

    /**
     * 获取响应对象
     */
    public function getResponse(): ResponseInterface;
}
```

### AbstractController

继承 `AbstractController` 基类获得更多功能：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;

#[Controller]
class BaseController extends AbstractController
{
    #[GetMapping("/")]
    public function index(): string
    {
        // 访问请求对象
        $request = $this->getRequest();
        $uri = $request->getUri();

        return sprintf("Hello from %s", $uri->getPath());
    }

    #[GetMapping("/info")]
    public function info(): array
    {
        // 访问响应对象
        $response = $this->getResponse();
        $headers = $response->getHeaders();

        return ['headers' => $headers];
    }

    public function initialize(): ?ResponseInterface
    {
        // 在每个请求开始前执行
        // 可以返回响应来中断请求
        return null;
    }
}
```

::: tip 何时使用基类？
- 需要访问请求/响应对象时
- 需要在请求处理前执行初始化逻辑时
- 需要复用控制器代码时
:::

## 依赖注入

### 构造函数注入

在控制器构造函数中注入服务：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\service\UserService;
use App\service\EmailService;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]
class UserController
{
    public function __construct(
        private UserService $userService,
        private EmailService $emailService
    ) {}

    #[GetMapping("/users/{id}")]
    public function show(int $id): array
    {
        return $this->userService->find($id);
    }

    #[GetMapping("/users/{id}/email")]
    public function sendEmail(int $id): array
    {
        $user = $this->userService->find($id);
        $this->emailService->sendWelcomeEmail($user);

        return ['sent' => true];
    }
}
```

### 注入多个服务

控制器可以注入任意数量的服务：

```php
<?php
#[Controller]
class OrderController
{
    public function __construct(
        private UserService $userService,
        private OrderService $orderService,
        private PaymentService $paymentService,
        private NotificationService $notificationService,
        private LoggerInterface $logger
    ) {}

    #[PostMapping("/orders")]
    public function create(): array
    {
        $this->logger->info('Creating order');

        $order = $this->orderService->create();
        $payment = $this->paymentService->process($order);
        $this->notificationService->notify($order);

        return $this->orderService->toArray($order);
    }
}
```

::: tip 依赖注入最佳实践
- 只注入真正需要的服务
- 使用接口而非具体实现
- 保持构造函数简洁，复杂逻辑放在方法中
:::

## 请求处理

### 获取请求参数

#### 路径参数

路径参数自动注入到方法参数：

```php
<?php
#[Controller]
class UserController
{
    #[GetMapping("/users/{id}")]
    public function show(int $id): array
    {
        // $id 自动从路径中提取
        return ['user_id' => $id];
    }
}
```

#### 查询参数

从请求对象获取查询参数：

```php
<?php
use Psr\Http\Message\ServerRequestInterface;

#[Controller]
class SearchController
{
    #[GetMapping("/search")]
    public function search(ServerRequestInterface $request): array
    {
        // 获取单个查询参数
        $query = $request->getQueryParams()['q'] ?? '';

        // 获取所有查询参数
        $params = $request->getQueryParams();

        return [
            'query' => $query,
            'page' => $params['page'] ?? 1,
            'limit' => $params['limit'] ?? 10,
        ];
    }
}
```

#### POST 数据

获取请求体数据：

```php
<?php
#[Controller]
class FormController
{
    #[PostMapping("/submit")]
    public function submit(ServerRequestInterface $request): array
    {
        // 获取解析后的请求体
        $data = $request->getParsedBody();

        return [
            'name' => $data['name'] ?? '',
            'email' => $data['email'] ?? '',
        ];
    }
}
```

#### 获取所有输入

创建辅助方法获取所有输入：

```php
<?php
use kuiper\web\controller\AbstractController;

#[Controller]
class BaseController extends AbstractController
{
    protected function getInput(ServerRequestInterface $request): array
    {
        $params = $request->getQueryParams();
        $body = $request->getParsedBody();

        return array_merge($params, $body ?? []);
    }

    #[GetMapping("/process")]
    public function process(ServerRequestInterface $request): array
    {
        $input = $this->getInput($request);

        return ['input' => $input];
    }
}
```

### 文件上传

处理上传的文件：

```php
<?php
use Psr\Http\Message\UploadedFileInterface;
use kuiper\web\controller\AbstractController;

#[Controller]
class UploadController extends AbstractController
{
    #[PostMapping("/upload")]
    public function upload(ServerRequestInterface $request): array
    {
        $uploadedFiles = $request->getUploadedFiles();

        /** @var UploadedFileInterface $file */
        $file = $uploadedFiles['file'] ?? null;

        if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
            return ['error' => 'No file uploaded'];
        }

        // 保存文件
        $filename = $this->moveUploadedFile($file);

        return [
            'success' => true,
            'filename' => $filename,
            'size' => $file->getSize(),
        ];
    }

    private function moveUploadedFile(UploadedFileInterface $file): string
    {
        $extension = pathinfo($file->getClientFilename(), PATHINFO_EXTENSION);
        $basename = bin2hex(random_bytes(8));
        $filename = sprintf('%s.%s', $basename, $extension);

        $file->moveTo(__DIR__ . '/../../uploads/' . $filename);

        return $filename;
    }
}
```

::: tip 文件上传注意事项
- 检查文件上传错误码
- 验证文件类型和大小
- 使用随机文件名避免冲突
- 限制上传目录权限
:::

### 获取 Header

获取请求头：

```php
<?php
#[Controller]
class HeaderController
{
    #[GetMapping("/info")]
    public function info(ServerRequestInterface $request): array
    {
        // 获取单个 header
        $userAgent = $request->getHeaderLine('User-Agent');

        // 获取所有 headers
        $headers = $request->getHeaders();

        return [
            'user_agent' => $userAgent,
            'accept_language' => $request->getHeaderLine('Accept-Language'),
            'all_headers' => array_keys($headers),
        ];
    }
}
```

## 响应生成

### 返回不同类型

控制器方法可以返回不同类型的响应：

```php
<?php
#[Controller]
class ResponseTypeController
{
    // 返回字符串
    #[GetMapping("/string")]
    public function stringResponse(): string
    {
        return "Plain text response";
    }

    // 返回数组（自动转换为 JSON）
    #[GetMapping("/json")]
    public function jsonResponse(): array
    {
        return [
            'status' => 'success',
            'data' => ['message' => 'Hello'],
        ];
    }

    // 返回 ResponseInterface
    #[GetMapping("/custom")]
    public function customResponse(): ResponseInterface
    {
        return new JsonResponse([
            'custom' => 'response',
        ], 200);
    }
}
```

### 设置响应头

```php
<?php
use Psr\Http\Message\ResponseInterface;

#[Controller]
class HeaderResponseController
{
    #[GetMapping("/download")]
    public function download(): ResponseInterface
    {
        return new Response(
            'File content',
            200,
            ['Content-Type' => 'application/octet-stream']
        );
    }
}
```

### 设置状态码

```php
<?php
#[Controller]
class StatusCodeController
{
    #[GetMapping("/created")]
    public function created(): array
    {
        return response(['id' => 1], 201);
    }

    #[GetMapping("/not-found")]
    public function notFound(): array
    {
        return response(['error' => 'Not found'], 404);
    }
}
```

## 完整示例

下面是一个完整的用户管理控制器：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\service\UserService;
use App\service\ValidationService;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\PutMapping;
use kuiper\web\attribute\DeleteMapping;
use kuiper\web\controller\AbstractController;

#[Controller]
class UserController extends AbstractController
{
    public function __construct(
        private UserService $userService,
        private ValidationService $validationService
    ) {}

    /**
     * 初始化方法
     */
    public function initialize(): ?ResponseInterface
    {
        // 可以在这里添加认证检查
        // if (!$this->isAuthenticated()) {
        //     return $this->unauthorized();
        // }
        return null;
    }

    /**
     * 列出所有用户
     * GET /users
     */
    #[GetMapping("/users")]
    public function index(ServerRequestInterface $request): array
    {
        $page = (int) ($request->getQueryParams()['page'] ?? 1);
        $limit = (int) ($request->getQueryParams()['limit'] ?? 10);

        $users = $this->userService->paginate($page, $limit);

        return [
            'data' => $users,
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => count($users),
            ],
        ];
    }

    /**
     * 显示单个用户
     * GET /users/{id}
     */
    #[GetMapping("/users/{id}")]
    public function show(int $id): array
    {
        $user = $this->userService->find($id);

        if (!$user) {
            return ['error' => 'User not found'], 404;
        }

        return $user;
    }

    /**
     * 创建新用户
     * POST /users
     */
    #[PostMapping("/users")]
    public function create(ServerRequestInterface $request): array
    {
        $data = $request->getParsedBody();

        // 验证输入
        $errors = $this->validationService->validate($data, [
            'name' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|min:8',
        ]);

        if (!empty($errors)) {
            return ['errors' => $errors], 422;
        }

        // 创建用户
        $user = $this->userService->create($data);

        return $user;
    }

    /**
     * 更新用户
     * PUT /users/{id}
     */
    #[PutMapping("/users/{id}")]
    public function update(int $id, ServerRequestInterface $request): array
    {
        $user = $this->userService->find($id);

        if (!$user) {
            return ['error' => 'User not found'], 404;
        }

        $data = $request->getParsedBody();

        $updated = $this->userService->update($user, $data);

        return $updated;
    }

    /**
     * 删除用户
     * DELETE /users/{id}
     */
    #[DeleteMapping("/users/{id}")]
    public function delete(int $id): array
    {
        $deleted = $this->userService->delete($id);

        if (!$deleted) {
            return ['error' => 'User not found'], 404;
        }

        return ['deleted' => true];
    }
}
```

## 控制器最佳实践

### 1. 单一职责

每个控制器应该专注于一个资源：

```php
<?php
// ✅ 好的做法
#[Controller]
class UserController { /* 用户相关操作 */ }

#[Controller]
class PostController { /* 文章相关操作 */ }

// ❌ 不好的做法
#[Controller]
class Controller
{
    public function users() { /* ... */ }
    public function posts() { /* ... */ }
    public function comments() { /* ... */ }
}
```

### 2. 依赖服务而非直接操作

```php
<?php
// ✅ 好的做法
#[Controller]
class UserController
{
    public function __construct(private UserService $userService) {}

    #[GetMapping("/users/{id}")]
    public function show(int $id): array
    {
        return $this->userService->find($id);
    }
}

// ❌ 不好的做法
#[Controller]
class UserController
{
    #[GetMapping("/users/{id}")]
    public function show(int $id): array
    {
        // 直接查询数据库
        return DB::table('users')->find($id);
    }
}
```

### 3. 使用类型提示

```php
<?php
// ✅ 好的做法
#[GetMapping("/users/{id}")]
public function show(int $id): array
{
    return $this->userService->find($id);
}

// ❌ 不好的做法
#[GetMapping("/users/{id}")]
public function show($id)
{
    return $this->userService->find($id);
}
```

### 4. 返回一致的响应格式

```php
<?php
#[Controller]
class ApiController extends AbstractController
{
    protected function success(array $data, int $code = 200): array
    {
        return [
            'success' => true,
            'data' => $data,
        ], $code;
    }

    protected function error(string $message, int $code = 400): array
    {
        return [
            'success' => false,
            'error' => $message,
        ], $code;
    }

    #[GetMapping("/users/{id}")]
    public function show(int $id): array
    {
        $user = $this->userService->find($id);

        if (!$user) {
            return $this->error('User not found', 404);
        }

        return $this->success($user);
    }
}
```

## 下一步

- 学习[中间件](middleware.md)以添加认证和授权
- 了解[请求响应](request-response.md)以深入理解 HTTP 消息
- 查看[错误处理](error-handling.md)以处理异常情况
