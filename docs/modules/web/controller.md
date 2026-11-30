# 控制器

控制器是处理 HTTP 请求并生成响应的核心组件。Kuiper Web 模块提供灵活的控制器基类和依赖注入集成。

::: warning 重要约定（先读）
- **返回值约束**：动作方法（路由方法）只能返回 `null` 或 `Psr\Http\Message\ResponseInterface`。返回字符串、数组等其它类型会抛出 `BadMethodCallException`；`return ['error' => '...'], 404;` 这类写法本身也是 PHP 语法错误。
- **基类要求**：控制器需继承 `kuiper\web\controller\AbstractController`，并在类中使用 `kuiper\web\controller\ControllerTrait`，才能使用 `$this->json()`、`$this->render()`、`$this->redirect()` 等辅助方法。
- **请求获取**：动作方法不支持注入 `ServerRequestInterface $request` 参数，只有路由参数会按位置传入。请在控制器内用 `$this->getRequest()`，或在任意位置使用 `kuiper\web\http\ServerRequestHolder::getRequest()`。
- **路由参数类型**：路由参数始终是 `string`，框架没有类型转换器；需要整数时请自行 `(int) $id`。
:::

## 控制器定义

### 基本控制器

使用 `#[Controller]` 属性定义控制器（已继承 `#[Component]`）：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]  // 标记为 Web 控制器
class HomeController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/")]
    public function index(): ResponseInterface
    {
        $response = $this->getResponse();
        $response->getBody()->write('Welcome to Kuiper!');

        return $response->withHeader('Content-Type', 'text/plain');
    }

    #[GetMapping("/about")]
    public function about(): ResponseInterface
    {
        return $this->json([
            'name' => 'Kuiper Framework',
            'version' => '1.0.0',
        ]);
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

继承 `AbstractController` 基类，并在类中使用 `ControllerTrait`，即可获得请求/响应访问和响应构造辅助方法：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class BaseController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/")]
    public function index(): ResponseInterface
    {
        // 通过 getRequest() 访问请求对象（动作方法不会注入请求参数）
        $request = $this->getRequest();
        $uri = $request->getUri();

        $response = $this->getResponse();
        $response->getBody()->write(sprintf('Hello from %s', $uri->getPath()));

        return $response->withHeader('Content-Type', 'text/plain');
    }

    #[GetMapping("/info")]
    public function info(): ResponseInterface
    {
        // 访问响应对象
        $response = $this->getResponse();
        $headers = $response->getHeaders();

        return $this->json(['headers' => $headers]);
    }

    public function initialize(): ?ResponseInterface
    {
        // 在每个请求开始前执行
        // 可以返回 ResponseInterface 来中断请求，返回 null 继续执行动作方法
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

use App\service\EmailService;
use App\service\UserService;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class UserController extends AbstractController
{
    use ControllerTrait;

    public function __construct(
        private UserService $userService,
        private EmailService $emailService
    ) {}

    #[GetMapping("/users/{id}")]
    public function show(string $id): ResponseInterface
    {
        // 路由参数恒为 string，需要整数时自行转换
        return $this->json($this->userService->find((int) $id));
    }

    #[GetMapping("/users/{id}/email")]
    public function sendEmail(string $id): ResponseInterface
    {
        $user = $this->userService->find((int) $id);
        $this->emailService->sendWelcomeEmail($user);

        return $this->json(['sent' => true]);
    }
}
```

### 注入多个服务

控制器可以注入任意数量的服务：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\service\NotificationService;
use App\service\OrderService;
use App\service\PaymentService;
use App\service\UserService;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\PostMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

#[Controller]
class OrderController extends AbstractController
{
    use ControllerTrait;

    public function __construct(
        private UserService $userService,
        private OrderService $orderService,
        private PaymentService $paymentService,
        private NotificationService $notificationService,
        private LoggerInterface $logger
    ) {}

    #[PostMapping("/orders")]
    public function create(): ResponseInterface
    {
        $this->logger->info('Creating order');

        $order = $this->orderService->create();
        $payment = $this->paymentService->process($order);
        $this->notificationService->notify($order);

        return $this->json($this->orderService->toArray($order));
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

路由参数按位置注入到动作方法参数，且类型恒为 `string`：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class UserController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/users/{id}")]
    public function show(string $id): ResponseInterface
    {
        // $id 自动从路径中提取，类型恒为 string，需要整数请自行转换
        return $this->json(['user_id' => (int) $id]);
    }
}
```

::: warning 不要声明 int 参数
`#[GetMapping("/users/{id}")] public function show(int $id)` 在请求到达时会抛 `TypeError`，因为框架不会把路径中的 `"1"` 转成整数。
:::

#### 查询参数

通过 `$this->getRequest()` 获取查询参数：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class SearchController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/search")]
    public function search(): ResponseInterface
    {
        // 获取所有查询参数
        $params = $this->getRequest()->getQueryParams();

        // 获取单个查询参数
        $query = $params['q'] ?? '';

        return $this->json([
            'query' => $query,
            'page' => $params['page'] ?? 1,
            'limit' => $params['limit'] ?? 10,
        ]);
    }
}
```

#### POST 数据

获取请求体数据：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\PostMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class FormController extends AbstractController
{
    use ControllerTrait;

    #[PostMapping("/submit")]
    public function submit(): ResponseInterface
    {
        // 获取解析后的请求体
        $data = (array) ($this->getRequest()->getParsedBody() ?? []);

        return $this->json([
            'name' => $data['name'] ?? '',
            'email' => $data['email'] ?? '',
        ]);
    }
}
```

#### 获取所有输入

创建辅助方法获取所有输入。辅助方法不是动作方法，可以自由接收参数：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

#[Controller]
class BaseController extends AbstractController
{
    use ControllerTrait;

    protected function getInput(ServerRequestInterface $request): array
    {
        $params = $request->getQueryParams();
        $body = (array) ($request->getParsedBody() ?? []);

        return array_merge($params, $body);
    }

    #[GetMapping("/process")]
    public function process(): ResponseInterface
    {
        $input = $this->getInput($this->getRequest());

        return $this->json(['input' => $input]);
    }
}
```

### 文件上传

处理上传的文件：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\PostMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UploadedFileInterface;

#[Controller]
class UploadController extends AbstractController
{
    use ControllerTrait;

    public function __construct(private ResponseFactoryInterface $responseFactory) {}

    #[PostMapping("/upload")]
    public function upload(): ResponseInterface
    {
        $uploadedFiles = $this->getRequest()->getUploadedFiles();

        /** @var UploadedFileInterface|null $file */
        $file = $uploadedFiles['file'] ?? null;

        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            return $this->jsonWithStatus(['error' => 'No file uploaded'], 400);
        }

        // 保存文件
        $filename = $this->moveUploadedFile($file);

        return $this->json([
            'success' => true,
            'filename' => $filename,
            'size' => $file->getSize(),
        ]);
    }

    private function moveUploadedFile(UploadedFileInterface $file): string
    {
        $extension = pathinfo($file->getClientFilename() ?? '', PATHINFO_EXTENSION);
        $basename = bin2hex(random_bytes(8));
        $filename = sprintf('%s.%s', $basename, $extension);

        $file->moveTo(__DIR__ . '/../../uploads/' . $filename);

        return $filename;
    }

    private function jsonWithStatus(mixed $payload, int $code): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($code);
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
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
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class HeaderController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/info")]
    public function info(): ResponseInterface
    {
        $request = $this->getRequest();

        // 获取单个 header
        $userAgent = $request->getHeaderLine('User-Agent');

        // 获取所有 headers
        $headers = $request->getHeaders();

        return $this->json([
            'user_agent' => $userAgent,
            'accept_language' => $request->getHeaderLine('Accept-Language'),
            'all_headers' => array_keys($headers),
        ]);
    }
}
```

## 响应生成

动作方法只能返回 `null` 或 `Psr\Http\Message\ResponseInterface`。生成响应的推荐方式：

- `$this->json($data)`：返回 JSON 响应（状态码 200）
- `$this->render($page, $context)`：渲染视图
- `$this->getResponse()`：拿框架传入的响应对象，写入响应体后返回
- `ResponseFactoryInterface::createResponse($code)`：创建指定状态码的响应（来自容器，可通过构造函数注入）

### 返回不同类型

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class ResponseTypeController extends AbstractController
{
    use ControllerTrait;

    public function __construct(private ResponseFactoryInterface $responseFactory) {}

    // 返回纯文本
    #[GetMapping("/string")]
    public function stringResponse(): ResponseInterface
    {
        $response = $this->getResponse();
        $response->getBody()->write('Plain text response');

        return $response->withHeader('Content-Type', 'text/plain');
    }

    // 返回 JSON（自动设置 Content-Type）
    #[GetMapping("/json")]
    public function jsonResponse(): ResponseInterface
    {
        return $this->json([
            'status' => 'success',
            'data' => ['message' => 'Hello'],
        ]);
    }

    // 返回自定义响应
    #[GetMapping("/custom")]
    public function customResponse(): ResponseInterface
    {
        $response = $this->responseFactory->createResponse();
        $response->getBody()->write(json_encode(['custom' => 'response'], JSON_THROW_ON_ERROR));

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Custom-Header', 'value');
    }
}
```

::: warning 注意
不存在 `JsonResponse` 类，也没有 `response()` 全局函数；`return ['data' => ...]`、`return "文本"` 都会抛 `BadMethodCallException`。
:::

### 设置响应头

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class HeaderResponseController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/download")]
    public function download(): ResponseInterface
    {
        $response = $this->getResponse();
        $response->getBody()->write('File content');

        return $response->withHeader('Content-Type', 'application/octet-stream');
    }
}
```

::: tip Slim PSR-7 Response 构造参数
如果确实需要直接 `new \Slim\Psr7\Response(...)`，其参数顺序是 `(int $status, array $headers, ?StreamInterface $body)`，**不是** `(body, status, headers)`。日常开发推荐 `createResponse()` / `$this->json()`，避免记错参数顺序。
:::

### 设置状态码

非 200 的 JSON 响应：先用 `ResponseFactoryInterface::createResponse($code)` 创建指定状态码的响应，写入响应体后再补上 `Content-Type` 头：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class StatusCodeController extends AbstractController
{
    use ControllerTrait;

    public function __construct(private ResponseFactoryInterface $responseFactory) {}

    #[GetMapping("/created")]
    public function created(): ResponseInterface
    {
        return $this->jsonWithStatus(['id' => 1], 201);
    }

    #[GetMapping("/not-found")]
    public function notFound(): ResponseInterface
    {
        return $this->jsonWithStatus(['error' => 'Not found'], 404);
    }

    private function jsonWithStatus(mixed $payload, int $code): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($code);
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
```

### 重定向

`redirect()` 的签名是 `redirect(string $url, int $code = 302): void`，它内部抛出 `RedirectException`，立即中断当前动作，由框架把异常转换为重定向响应。因此它没有返回值，**不能**写 `return $this->redirect(...)`：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;

#[Controller]
class RedirectController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/old")]
    public function oldPage(): void
    {
        // 调用后抛出 RedirectException，后续代码不会执行
        $this->redirect('/new', 302);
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
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\DeleteMapping;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\PutMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class UserController extends AbstractController
{
    use ControllerTrait;

    public function __construct(
        private UserService $userService,
        private ValidationService $validationService,
        private ResponseFactoryInterface $responseFactory
    ) {}

    /**
     * 初始化方法
     */
    public function initialize(): ?ResponseInterface
    {
        // 可以在这里添加认证检查
        // if (!$this->isAuthenticated()) {
        //     return $this->jsonWithStatus(['error' => 'Unauthorized'], 401);
        // }
        return null;
    }

    /**
     * 列出所有用户
     * GET /users
     */
    #[GetMapping("/users")]
    public function index(): ResponseInterface
    {
        $query = $this->getRequest()->getQueryParams();
        $page = (int) ($query['page'] ?? 1);
        $limit = (int) ($query['limit'] ?? 10);

        $users = $this->userService->paginate($page, $limit);

        return $this->json([
            'data' => $users,
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => count($users),
            ],
        ]);
    }

    /**
     * 显示单个用户
     * GET /users/{id}
     */
    #[GetMapping("/users/{id}")]
    public function show(string $id): ResponseInterface
    {
        $user = $this->userService->find((int) $id);

        if ($user === null) {
            return $this->jsonWithStatus(['error' => 'User not found'], 404);
        }

        return $this->json($user);
    }

    /**
     * 创建新用户
     * POST /users
     */
    #[PostMapping("/users")]
    public function create(): ResponseInterface
    {
        $data = (array) ($this->getRequest()->getParsedBody() ?? []);

        // 验证输入
        $errors = $this->validationService->validate($data, [
            'name' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|min:8',
        ]);

        if (!empty($errors)) {
            return $this->jsonWithStatus(['errors' => $errors], 422);
        }

        // 创建用户
        $user = $this->userService->create($data);

        return $this->jsonWithStatus($user, 201);
    }

    /**
     * 更新用户
     * PUT /users/{id}
     */
    #[PutMapping("/users/{id}")]
    public function update(string $id): ResponseInterface
    {
        $user = $this->userService->find((int) $id);

        if ($user === null) {
            return $this->jsonWithStatus(['error' => 'User not found'], 404);
        }

        $data = (array) ($this->getRequest()->getParsedBody() ?? []);
        $updated = $this->userService->update($user, $data);

        return $this->json($updated);
    }

    /**
     * 删除用户
     * DELETE /users/{id}
     */
    #[DeleteMapping("/users/{id}")]
    public function delete(string $id): ResponseInterface
    {
        $deleted = $this->userService->delete((int) $id);

        if (!$deleted) {
            return $this->jsonWithStatus(['error' => 'User not found'], 404);
        }

        return $this->json(['deleted' => true]);
    }

    private function jsonWithStatus(mixed $payload, int $code): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($code);
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
```

## 控制器最佳实践

### 1. 单一职责

每个控制器应该专注于一个资源：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;

// ✅ 好的做法：一个控制器只负责一个资源
#[Controller]
class UserController extends AbstractController
{
    use ControllerTrait;
    // 用户相关操作
}

#[Controller]
class PostController extends AbstractController
{
    use ControllerTrait;
    // 文章相关操作
}
```

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;

// ❌ 不好的做法：一个控制器承担所有资源
#[Controller]
class EverythingController extends AbstractController
{
    use ControllerTrait;

    public function users() { /* ... */ }
    public function posts() { /* ... */ }
    public function comments() { /* ... */ }
}
```

### 2. 依赖服务而非直接操作

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\service\UserService;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

// ✅ 好的做法：通过注入的服务访问数据
#[Controller]
class UserController extends AbstractController
{
    use ControllerTrait;

    public function __construct(private UserService $userService) {}

    #[GetMapping("/users/{id}")]
    public function show(string $id): ResponseInterface
    {
        return $this->json($this->userService->find((int) $id));
    }
}
```

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

// ❌ 不好的做法：控制器直接查询数据库
#[Controller]
class DbUserController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/users/{id}")]
    public function show(string $id): ResponseInterface
    {
        return $this->json(DB::table('users')->find((int) $id));
    }
}
```

### 3. 使用类型提示

路由参数恒为传入的路径字符串，类型提示必须与框架实际传入的值一致：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\service\UserService;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

// ✅ 好的做法：声明 string，在方法体内转换
class TypedUserController extends AbstractController
{
    use ControllerTrait;

    public function __construct(private UserService $userService) {}

    #[GetMapping("/users/{id}")]
    public function show(string $id): ResponseInterface
    {
        return $this->json($this->userService->find((int) $id));
    }
}
```

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\service\UserService;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

// ❌ 不好的做法：声明 int 会在请求到达时抛 TypeError
class BadTypedUserController extends AbstractController
{
    use ControllerTrait;

    public function __construct(private UserService $userService) {}

    #[GetMapping("/users/{id}")]
    public function show(int $id): ResponseInterface
    {
        return $this->json($this->userService->find($id));
    }
}
```

### 4. 返回一致的响应格式

用辅助方法统一包装 JSON 响应（辅助方法返回 `ResponseInterface`，不是数组）：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\service\UserService;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class ApiController extends AbstractController
{
    use ControllerTrait;

    public function __construct(
        private UserService $userService,
        private ResponseFactoryInterface $responseFactory
    ) {}

    protected function success(mixed $data, int $code = 200): ResponseInterface
    {
        return $this->jsonWithStatus([
            'success' => true,
            'data' => $data,
        ], $code);
    }

    protected function error(string $message, int $code = 400): ResponseInterface
    {
        return $this->jsonWithStatus([
            'success' => false,
            'error' => $message,
        ], $code);
    }

    #[GetMapping("/users/{id}")]
    public function show(string $id): ResponseInterface
    {
        $user = $this->userService->find((int) $id);

        if ($user === null) {
            return $this->error('User not found', 404);
        }

        return $this->success($user);
    }

    private function jsonWithStatus(mixed $payload, int $code): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($code);
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
```

## 下一步

- 学习[中间件](middleware.md)以添加认证和授权
- 了解[请求响应](request-response.md)以深入理解 HTTP 消息
- 查看[错误处理](error-handling.md)以处理异常情况
