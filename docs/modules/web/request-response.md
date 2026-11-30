# 请求和响应

Kuiper Web 模块完全遵循 PSR-7 标准，提供统一的接口来处理 HTTP 请求和响应。理解请求和响应对象是构建 Web 应用的基础。

## 请求对象

### ServerRequestInterface

请求对象实现了 `Psr\Http\Message\ServerRequestInterface` 接口：

```php
<?php
use Psr\Http\Message\ServerRequestInterface;

#[Controller]
class RequestController
{
    #[GetMapping("/info")]
    public function info(ServerRequestInterface $request): array
    {
        return [
            'method' => $request->getMethod(),
            'uri' => (string) $request->getUri(),
            'protocol' => $request->getProtocolVersion(),
        ];
    }
}
```

### 获取请求方法

获取 HTTP 请求方法：

```php
<?php
#[Controller]
class MethodController
{
    public function handle(ServerRequestInterface $request): array
    {
        $method = $request->getMethod();  // GET, POST, PUT, DELETE 等

        return ['method' => $method];
    }

    #[GetMapping("/get-only")]
    public function getOnly(ServerRequestInterface $request): array
    {
        if ($request->getMethod() !== 'GET') {
            return ['error' => 'Method not allowed'], 405;
        }

        return ['message' => 'GET request'];
    }
}
```

### 获取请求参数

#### 查询参数（Query String）

获取 URL 查询参数：

```php
<?php
#[Controller]
class QueryController
{
    #[GetMapping("/search")]
    public function search(ServerRequestInterface $request): array
    {
        // 获取所有查询参数
        $params = $request->getQueryParams();

        // 获取单个参数（带默认值）
        $query = $params['q'] ?? '';
        $page = (int) ($params['page'] ?? 1);
        $limit = (int) ($params['limit'] ?? 10);

        return [
            'query' => $query,
            'page' => $page,
            'limit' => $limit,
        ];
    }

    #[GetMapping("/filter")]
    public function filter(ServerRequestInterface $request): array
    {
        // 检查参数是否存在
        $params = $request->getQueryParams();
        $hasFilter = isset($params['filter']);

        return [
            'has_filter' => $hasFilter,
            'filter_value' => $params['filter'] ?? null,
        ];
    }
}
```

::: tip 查询参数最佳实践
- 为所有参数提供默认值
- 验证参数类型和范围
- 使用明确的参数名称
:::

#### POST 数据

获取请求体数据：

```php
<?php
#[Controller]
class PostDataController
{
    #[PostMapping("/submit")]
    public function submit(ServerRequestInterface $request): array
    {
        // 获取解析后的请求体
        $data = $request->getParsedBody();

        // 获取原始请求体
        $rawBody = (string) $request->getBody();

        return [
            'parsed' => $data,
            'raw' => $rawBody,
        ];
    }

    #[PostMapping("/form")]
    public function form(ServerRequestInterface $request): array
    {
        // 获取表单数据
        $data = $request->getParsedBody();

        $name = $data['name'] ?? '';
        $email = $data['email'] ?? '';

        return [
            'name' => $name,
            'email' => $email,
        ];
    }
}
```

#### 路径参数

路径参数自动注入到方法参数：

```php
<?php
#[Controller]
class PathParamController
{
    #[GetMapping("/users/{id}")]
    public function user(int $id): array
    {
        // $id 自动从路径中提取
        return ['user_id' => $id];
    }

    #[GetMapping("/posts/{postId}/comments/{commentId}")]
    public function comment(int $postId, int $commentId): array
    {
        return [
            'post_id' => $postId,
            'comment_id' => $commentId,
        ];
    }
}
```

#### 合并所有输入

创建辅助方法获取所有输入：

```php
<?php
use kuiper\web\controller\AbstractController;

#[Controller]
class InputController extends AbstractController
{
    /**
     * 获取所有输入数据（查询参数 + 请求体）
     */
    protected function getAllInput(ServerRequestInterface $request): array
    {
        $queryParams = $request->getQueryParams();
        $bodyParams = $request->getParsedBody() ?? [];

        return array_merge($queryParams, $bodyParams);
    }

    #[PostMapping("/process")]
    public function process(ServerRequestInterface $request): array
    {
        $input = $this->getAllInput($request);

        return ['input' => $input];
    }
}
```

### 文件上传

#### 单文件上传

```php
<?php
use Psr\Http\Message\UploadedFileInterface;

#[Controller]
class UploadController
{
    #[PostMapping("/upload")]
    public function upload(ServerRequestInterface $request): array
    {
        $uploadedFiles = $request->getUploadedFiles();

        /** @var UploadedFileInterface $file */
        $file = $uploadedFiles['file'] ?? null;

        if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
            return ['error' => 'No file uploaded'], 400;
        }

        // 验证文件
        if ($file->getSize() > 5 * 1024 * 1024) {  // 5MB
            return ['error' => 'File too large'], 400;
        }

        // 保存文件
        $filename = $this->saveUploadedFile($file);

        return [
            'success' => true,
            'filename' => $filename,
            'size' => $file->getSize(),
            'type' => $file->getClientMediaType(),
        ];
    }

    private function saveUploadedFile(UploadedFileInterface $file): string
    {
        $extension = pathinfo($file->getClientFilename(), PATHINFO_EXTENSION);
        $basename = bin2hex(random_bytes(8));
        $filename = sprintf('%s.%s', $basename, $extension);

        $uploadDir = __DIR__ . '/../../uploads/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $file->moveTo($uploadDir . $filename);

        return $filename;
    }
}
```

#### 多文件上传

```php
<?php
#[Controller]
class MultiUploadController
{
    #[PostMapping("/upload-multiple")]
    public function uploadMultiple(ServerRequestInterface $request): array
    {
        $uploadedFiles = $request->getUploadedFiles();

        /** @var UploadedFileInterface[] $files */
        $files = $uploadedFiles['files'] ?? [];

        if (empty($files)) {
            return ['error' => 'No files uploaded'], 400;
        }

        $savedFiles = [];
        foreach ($files as $file) {
            if ($file->getError() === UPLOAD_ERR_OK) {
                $filename = $this->saveUploadedFile($file);
                $savedFiles[] = $filename;
            }
        }

        return [
            'success' => true,
            'files' => $savedFiles,
        ];
    }
}
```

::: tip 文件上传最佳实践
- 始终验证文件大小
- 验证文件类型（MIME 类型和扩展名）
- 使用随机文件名避免冲突
- 限制上传目录权限
- 扫描上传的文件是否存在恶意内容
:::

### 获取请求头

```php
<?php
#[Controller]
class HeaderController
{
    #[GetMapping("/headers")]
    public function headers(ServerRequestInterface $request): array
    {
        // 获取单个 header
        $userAgent = $request->getHeaderLine('User-Agent');
        $accept = $request->getHeaderLine('Accept');

        // 获取所有 headers
        $allHeaders = $request->getHeaders();

        // 检查 header 是否存在
        $hasAuth = $request->hasHeader('Authorization');

        return [
            'user_agent' => $userAgent,
            'accept' => $accept,
            'has_auth' => $hasAuth,
            'all_headers' => array_keys($allHeaders),
        ];
    }

    #[GetMapping("/bearer")]
    public function bearer(ServerRequestInterface $request): array
    {
        $authHeader = $request->getHeaderLine('Authorization');

        if (!str_starts_with($authHeader, 'Bearer ')) {
            return ['error' => 'Invalid token'], 401;
        }

        $token = substr($authHeader, 7);  // 移除 "Bearer " 前缀

        return ['token' => $token];
    }
}
```

### 获取 Cookie

```php
<?php
#[Controller]
class CookieController
{
    #[GetMapping("/cookies")]
    public function cookies(ServerRequestInterface $request): array
    {
        // 获取所有 cookies
        $cookies = $request->getCookieParams();

        return ['cookies' => $cookies];
    }

    #[GetMapping("/session")]
    public function session(ServerRequestInterface $request): array
    {
        $sessionId = $request->getCookieParams()['session_id'] ?? null;

        if (!$sessionId) {
            return ['error' => 'No session'], 401;
        }

        return ['session_id' => $sessionId];
    }
}
```

### 获取客户端信息

```php
<?php
#[Controller]
class ClientInfoController
{
    #[GetMapping("/client-info")]
    public function clientInfo(ServerRequestInterface $request): array
    {
        // 获取客户端 IP 地址
        $ip = $this->getClientIp($request);

        // 获取 User-Agent
        $userAgent = $request->getHeaderLine('User-Agent');

        return [
            'ip' => $ip,
            'user_agent' => $userAgent,
        ];
    }

    private function getClientIp(ServerRequestInterface $request): string
    {
        $serverParams = $request->getServerParams();

        // 检查代理头部
        $headers = [
            'HTTP_X_FORWARDED_FOR',
            'HTTP_CLIENT_IP',
            'HTTP_X_REAL_IP',
            'REMOTE_ADDR',
        ];

        foreach ($headers as $header) {
            $ip = $serverParams[$header] ?? null;
            if ($ip && filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }

        return '0.0.0.0';
    }
}
```

## 响应对象

### ResponseInterface

响应对象实现了 `Psr\Http\Message\ResponseInterface` 接口：

```php
<?php
use Psr\Http\Message\ResponseInterface;

#[Controller]
class ResponseController
{
    #[GetMapping("/simple")]
    public function simple(): string
    {
        return "Simple response";
    }

    #[GetMapping("/json")]
    public function json(): array
    {
        return ['key' => 'value'];
    }

    #[GetMapping("/custom")]
    public function custom(): ResponseInterface
    {
        return new JsonResponse(
            ['data' => 'custom'],
            200,
            ['X-Custom-Header' => 'value']
        );
    }
}
```

### 设置响应头

```php
<?php
#[Controller]
class ResponseHeaderController
{
    #[GetMapping("/download")]
    public function download(): ResponseInterface
    {
        $content = "File content";

        return new Response(
            $content,
            200,
            [
                'Content-Type' => 'text/plain',
                'Content-Disposition' => 'attachment; filename="file.txt"',
                'Content-Length' => strlen($content),
            ]
        );
    }

    #[GetMapping("/cache")]
    public function cache(): ResponseInterface
    {
        return new Response(
            json_encode(['data' => 'cached']),
            200,
            [
                'Content-Type' => 'application/json',
                'Cache-Control' => 'public, max-age=3600',
                'Expires' => gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT',
            ]
        );
    }
}
```

### 设置响应状态码

```php
<?php
#[Controller]
class StatusCodeController
{
    #[GetMapping("/created")]
    public function created(): array
    {
        return ['created' => true];
        // 框架会自动使用 201 状态码
    }

    #[GetMapping("/not-found")]
    public function notFound(): array
    {
        return ['error' => 'Resource not found'];
        // 需要手动设置 404 状态码
    }

    #[GetMapping("/error")]
    public function error(): ResponseInterface
    {
        return new JsonResponse(
            ['error' => 'Server error'],
            500
        );
    }

    #[GetMapping("/redirect")]
    public function redirect(): ResponseInterface
    {
        return new Response(
            '',
            302,
            ['Location' => '/target']
        );
    }
}
```

::: details 常用 HTTP 状态码
| 状态码 | 名称 | 使用场景 |
|--------|------|----------|
| 200 | OK | 请求成功 |
| 201 | Created | 资源创建成功 |
| 204 | No Content | 请求成功但无返回内容 |
| 301 | Moved Permanently | 永久重定向 |
| 302 | Found | 临时重定向 |
| 400 | Bad Request | 请求参数错误 |
| 401 | Unauthorized | 未认证 |
| 403 | Forbidden | 无权限 |
| 404 | Not Found | 资源不存在 |
| 422 | Unprocessable Entity | 验证失败 |
| 500 | Internal Server Error | 服务器错误 |
:::

### Cookie 操作

#### 设置 Cookie

```php
<?php
#[Controller]
class CookieSetController
{
    #[GetMapping("/set-cookie")]
    public function setCookie(): ResponseInterface
    {
        $response = new Response('Cookie set');

        return $response->withAddedHeader(
            'Set-Cookie',
            'name=value; Path=/; HttpOnly; Secure; SameSite=Strict'
        );
    }

    #[GetMapping("/set-cookie-expire")]
    public function setCookieExpire(): ResponseInterface
    {
        $expireTime = time() + 3600;  // 1 小时后过期

        $response = new Response('Cookie set with expiration');

        return $response->withAddedHeader(
            'Set-Cookie',
            sprintf(
                'session=abc123; Path=/; Expires=%s; HttpOnly; Secure',
                gmdate('D, d M Y H:i:s T', $expireTime)
            )
        );
    }
}
```

#### 读取 Cookie

```php
<?php
#[Controller]
class CookieReadController
{
    #[GetMapping("/read-cookie")]
    public function readCookie(ServerRequestInterface $request): array
    {
        $cookies = $request->getCookieParams();

        return [
            'session' => $cookies['session'] ?? null,
            'user' => $cookies['user'] ?? null,
        ];
    }
}
```

### JSON 响应

返回 JSON 数据是 API 开发的常见需求：

```php
<?php
use Psr\Http\Message\ResponseInterface;

#[Controller]
class JsonController
{
    #[GetMapping("/api/users")]
    public function listUsers(): array
    {
        return [
            'data' => [
                ['id' => 1, 'name' => 'Alice'],
                ['id' => 2, 'name' => 'Bob'],
            ],
            'meta' => [
                'total' => 2,
                'page' => 1,
            ],
        ];
    }

    #[PostMapping("/api/users")]
    public function createUser(ServerRequestInterface $request): ResponseInterface
    {
        $data = $request->getParsedBody();

        // 验证数据
        if (empty($data['name'])) {
            return new JsonResponse(
                ['error' => 'Name is required'],
                422
            );
        }

        // 创建用户
        $user = [
            'id' => 3,
            'name' => $data['name'],
        ];

        return new JsonResponse($user, 201);
    }

    #[GetMapping("/api/error")]
    public function error(): ResponseInterface
    {
        return new JsonResponse(
            [
                'error' => 'Validation failed',
                'messages' => [
                    'name' => 'Name is required',
                    'email' => 'Email is invalid',
                ],
            ],
            422
        );
    }
}
```

## 完整示例

下面是一个完整的 REST API 控制器示例：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\service\UserService;
use App\service\ValidatorService;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\PutMapping;
use kuiper\web\attribute\DeleteMapping;

#[Controller]
class ApiUserController
{
    public function __construct(
        private UserService $userService,
        private ValidatorService $validator
    ) {}

    /**
     * 列出用户
     * GET /api/users
     */
    #[GetMapping("/api/users")]
    public function index(ServerRequestInterface $request): array
    {
        $params = $request->getQueryParams();
        $page = (int) ($params['page'] ?? 1);
        $limit = (int) ($params['limit'] ?? 10);
        $search = $params['search'] ?? '';

        $users = $this->userService->paginate($page, $limit, $search);

        return [
            'data' => $users['items'],
            'meta' => [
                'total' => $users['total'],
                'page' => $page,
                'limit' => $limit,
            ],
        ];
    }

    /**
     * 获取单个用户
     * GET /api/users/{id}
     */
    #[GetMapping("/api/users/{id}")]
    public function show(int $id): ResponseInterface
    {
        $user = $this->userService->find($id);

        if (!$user) {
            return new JsonResponse(['error' => 'User not found'], 404);
        }

        return new JsonResponse($user);
    }

    /**
     * 创建用户
     * POST /api/users
     */
    #[PostMapping("/api/users")]
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $data = $request->getParsedBody();

        // 验证
        $errors = $this->validator->validate($data, [
            'name' => 'required|string|min:2',
            'email' => 'required|email',
            'password' => 'required|min:8',
        ]);

        if (!empty($errors)) {
            return new JsonResponse(['errors' => $errors], 422);
        }

        // 创建
        $user = $this->userService->create($data);

        return new JsonResponse($user, 201);
    }

    /**
     * 更新用户
     * PUT /api/users/{id}
     */
    #[PutMapping("/api/users/{id}")]
    public function update(int $id, ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->userService->find($id);

        if (!$user) {
            return new JsonResponse(['error' => 'User not found'], 404);
        }

        $data = $request->getParsedBody();

        // 验证
        $errors = $this->validator->validate($data, [
            'name' => 'sometimes|string|min:2',
            'email' => 'sometimes|email',
        ]);

        if (!empty($errors)) {
            return new JsonResponse(['errors' => $errors], 422);
        }

        // 更新
        $updated = $this->userService->update($user, $data);

        return new JsonResponse($updated);
    }

    /**
     * 删除用户
     * DELETE /api/users/{id}
     */
    #[DeleteMapping("/api/users/{id}")]
    public function delete(int $id): ResponseInterface
    {
        $deleted = $this->userService->delete($id);

        if (!$deleted) {
            return new JsonResponse(['error' => 'User not found'], 404);
        }

        return new JsonResponse(['deleted' => true]);
    }
}
```

## 最佳实践

### 1. 始终验证输入

```php
<?php
// ✅ 好的做法
#[PostMapping("/submit")]
public function submit(ServerRequestInterface $request): ResponseInterface
{
    $data = $request->getParsedBody();

    $errors = $this->validator->validate($data, $rules);
    if (!empty($errors)) {
        return new JsonResponse(['errors' => $errors], 422);
    }

    // 处理数据
}

// ❌ 不好的做法
#[PostMapping("/submit")]
public function submit(ServerRequestInterface $request): ResponseInterface
{
    $data = $request->getParsedBody();

    // 直接使用数据，不验证
    $this->service->process($data);
}
```

### 2. 使用适当的 HTTP 状态码

```php
<?php
// ✅ 好的做法
if (!$user) {
    return new JsonResponse(['error' => 'Not found'], 404);
}

if ($errors) {
    return new JsonResponse(['errors' => $errors], 422);
}

return new JsonResponse($user, 200);

// ❌ 不好的做法
if (!$user) {
    return new JsonResponse(['error' => 'Not found'], 200);  // 错误状态码
}
```

### 3. 统一响应格式

```php
<?php
// ✅ 好的做法：统一的响应格式
return [
    'success' => true,
    'data' => $data,
    'meta' => ['page' => 1],
];

// 错误响应
return [
    'success' => false,
    'error' => 'Error message',
    'errors' => ['field' => 'validation error'],
];
```

### 4. 分离业务逻辑

```php
<?php
// ✅ 好的做法：控制器只处理 HTTP，业务逻辑在 Service 中
#[PostMapping("/orders")]
public function createOrder(ServerRequestInterface $request): ResponseInterface
{
    $data = $request->getParsedBody();
    $order = $this->orderService->create($data);
    return new JsonResponse($order, 201);
}

// ❌ 不好的做法：控制器包含业务逻辑
#[PostMapping("/orders")]
public function createOrder(ServerRequestInterface $request): ResponseInterface
{
    $data = $request->getParsedBody();
    // 大量业务逻辑
    $order = new Order();
    $order->setUser($this->userRepository->find($data['user_id']));
    // ...
}
```

## 下一步

- 学习[视图集成](views.md)以渲染 HTML 页面
- 查看[错误处理](error-handling.md)以处理异常
- 了解[测试](testing.md)以编写测试用例
