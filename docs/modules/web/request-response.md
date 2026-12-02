# 请求和响应

Kuiper Web 模块完全遵循 PSR-7 标准，提供统一的接口来处理 HTTP 请求和响应。理解请求和响应对象是构建 Web 应用的基础。

::: warning 重要约定（先读）
- **返回值约束**：动作方法（路由方法）只能返回 `null` 或 `Psr\Http\Message\ResponseInterface`。返回字符串、数组会抛 `BadMethodCallException`；`return ['error' => '...'], 404;` 是 PHP 语法错误，必须改成构造响应对象。
- **请求获取**：动作方法不支持注入 `ServerRequestInterface $request` 参数，只有路由参数会按位置传入。请在控制器内用 `$this->getRequest()`，或在其它位置使用 `kuiper\web\http\ServerRequestHolder::getRequest(): ?ServerRequestInterface`。
- **路由参数类型**：路由参数始终是 `string`，框架没有类型转换器；需要整数时请自行 `(int) $id`。
- **基类要求**：控制器需继承 `kuiper\web\controller\AbstractController` 并使用 `kuiper\web\controller\ControllerTrait`，才能使用 `$this->json()`、`$this->render()`、`$this->redirect()` 等辅助方法。
:::

## 请求对象

### ServerRequestInterface

请求对象实现了 `Psr\Http\Message\ServerRequestInterface` 接口。动作方法不会注入请求参数，需要在控制器内通过 `$this->getRequest()` 获取：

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
class RequestController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/info")]
    public function info(): ResponseInterface
    {
        $request = $this->getRequest();

        return $this->json([
            'method' => $request->getMethod(),
            'uri' => (string) $request->getUri(),
            'protocol' => $request->getProtocolVersion(),
        ]);
    }
}
```

::: tip 在非控制器代码中获取请求
如果不在控制器方法内（例如 Service、事件监听器），可以使用静态方法：

```php
<?php

use kuiper\web\http\ServerRequestHolder;

$request = ServerRequestHolder::getRequest(); // ?ServerRequestInterface，未设置时返回 null
```
:::

### 获取请求方法

获取 HTTP 请求方法：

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
class MethodController extends AbstractController
{
    use ControllerTrait;

    public function __construct(private ResponseFactoryInterface $responseFactory) {}

    #[GetMapping("/get-only")]
    public function getOnly(): ResponseInterface
    {
        $method = $this->getRequest()->getMethod();  // GET, POST, PUT, DELETE 等

        if ($method !== 'GET') {
            return $this->jsonWithStatus(['error' => 'Method not allowed'], 405);
        }

        return $this->json(['method' => $method]);
    }

    private function jsonWithStatus(mixed $payload, int $code): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($code);
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
```

### 获取请求参数

#### 查询参数（Query String）

通过 `$this->getRequest()->getQueryParams()` 获取 URL 查询参数：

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
class QueryController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/search")]
    public function search(): ResponseInterface
    {
        // 获取所有查询参数
        $params = $this->getRequest()->getQueryParams();

        // 获取单个参数（带默认值）
        $query = $params['q'] ?? '';
        $page = (int) ($params['page'] ?? 1);
        $limit = (int) ($params['limit'] ?? 10);

        return $this->json([
            'query' => $query,
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    #[GetMapping("/filter")]
    public function filter(): ResponseInterface
    {
        // 检查参数是否存在
        $params = $this->getRequest()->getQueryParams();
        $hasFilter = isset($params['filter']);

        return $this->json([
            'has_filter' => $hasFilter,
            'filter_value' => $params['filter'] ?? null,
        ]);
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
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\PostMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class PostDataController extends AbstractController
{
    use ControllerTrait;

    #[PostMapping("/submit")]
    public function submit(): ResponseInterface
    {
        $request = $this->getRequest();

        // 获取解析后的请求体
        $data = $request->getParsedBody();

        // 获取原始请求体
        $rawBody = (string) $request->getBody();

        return $this->json([
            'parsed' => $data,
            'raw' => $rawBody,
        ]);
    }

    #[PostMapping("/form")]
    public function form(): ResponseInterface
    {
        // 获取表单数据
        $data = (array) ($this->getRequest()->getParsedBody() ?? []);

        return $this->json([
            'name' => $data['name'] ?? '',
            'email' => $data['email'] ?? '',
        ]);
    }
}
```

#### 路径参数

路由参数按位置注入到方法参数，且类型恒为 `string`：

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
class PathParamController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/users/{id}")]
    public function user(string $id): ResponseInterface
    {
        // $id 自动从路径中提取，类型恒为 string，需要整数请自行转换
        return $this->json(['user_id' => (int) $id]);
    }

    #[GetMapping("/posts/{postId}/comments/{commentId}")]
    public function comment(string $postId, string $commentId): ResponseInterface
    {
        return $this->json([
            'post_id' => (int) $postId,
            'comment_id' => (int) $commentId,
        ]);
    }
}
```

#### 合并所有输入

创建辅助方法获取所有输入（辅助方法不是动作方法，可以自由接收参数）：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\PostMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

#[Controller]
class InputController extends AbstractController
{
    use ControllerTrait;

    /**
     * 获取所有输入数据（查询参数 + 请求体）
     */
    protected function getAllInput(ServerRequestInterface $request): array
    {
        $queryParams = $request->getQueryParams();
        $bodyParams = (array) ($request->getParsedBody() ?? []);

        return array_merge($queryParams, $bodyParams);
    }

    #[PostMapping("/process")]
    public function process(): ResponseInterface
    {
        $input = $this->getAllInput($this->getRequest());

        return $this->json(['input' => $input]);
    }
}
```

### 文件上传

#### 单文件上传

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

        // 验证文件
        if ($file->getSize() !== null && $file->getSize() > 5 * 1024 * 1024) {  // 5MB
            return $this->jsonWithStatus(['error' => 'File too large'], 400);
        }

        // 保存文件
        $filename = $this->saveUploadedFile($file);

        return $this->json([
            'success' => true,
            'filename' => $filename,
            'size' => $file->getSize(),
            'type' => $file->getClientMediaType(),
        ]);
    }

    private function saveUploadedFile(UploadedFileInterface $file): string
    {
        $extension = pathinfo($file->getClientFilename() ?? '', PATHINFO_EXTENSION);
        $basename = bin2hex(random_bytes(8));
        $filename = sprintf('%s.%s', $basename, $extension);

        $uploadDir = __DIR__ . '/../../uploads/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $file->moveTo($uploadDir . $filename);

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

#### 多文件上传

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
class MultiUploadController extends AbstractController
{
    use ControllerTrait;

    public function __construct(private ResponseFactoryInterface $responseFactory) {}

    #[PostMapping("/upload-multiple")]
    public function uploadMultiple(): ResponseInterface
    {
        $uploadedFiles = $this->getRequest()->getUploadedFiles();

        /** @var UploadedFileInterface[] $files */
        $files = $uploadedFiles['files'] ?? [];

        if (empty($files)) {
            return $this->jsonWithStatus(['error' => 'No files uploaded'], 400);
        }

        $savedFiles = [];
        foreach ($files as $file) {
            if ($file->getError() === UPLOAD_ERR_OK) {
                $savedFiles[] = $this->saveUploadedFile($file);
            }
        }

        return $this->json([
            'success' => true,
            'files' => $savedFiles,
        ]);
    }

    private function saveUploadedFile(UploadedFileInterface $file): string
    {
        $extension = pathinfo($file->getClientFilename() ?? '', PATHINFO_EXTENSION);
        $basename = bin2hex(random_bytes(8));
        $filename = sprintf('%s.%s', $basename, $extension);

        $uploadDir = __DIR__ . '/../../uploads/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $file->moveTo($uploadDir . $filename);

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
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class HeaderController extends AbstractController
{
    use ControllerTrait;

    public function __construct(private ResponseFactoryInterface $responseFactory) {}

    #[GetMapping("/headers")]
    public function headers(): ResponseInterface
    {
        $request = $this->getRequest();

        // 获取单个 header
        $userAgent = $request->getHeaderLine('User-Agent');
        $accept = $request->getHeaderLine('Accept');

        // 获取所有 headers
        $allHeaders = $request->getHeaders();

        // 检查 header 是否存在
        $hasAuth = $request->hasHeader('Authorization');

        return $this->json([
            'user_agent' => $userAgent,
            'accept' => $accept,
            'has_auth' => $hasAuth,
            'all_headers' => array_keys($allHeaders),
        ]);
    }

    #[GetMapping("/bearer")]
    public function bearer(): ResponseInterface
    {
        $authHeader = $this->getRequest()->getHeaderLine('Authorization');

        if (!str_starts_with($authHeader, 'Bearer ')) {
            return $this->jsonWithStatus(['error' => 'Invalid token'], 401);
        }

        $token = substr($authHeader, 7);  // 移除 "Bearer " 前缀

        return $this->json(['token' => $token]);
    }

    private function jsonWithStatus(mixed $payload, int $code): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($code);
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
```

### 获取 Cookie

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
class CookieController extends AbstractController
{
    use ControllerTrait;

    public function __construct(private ResponseFactoryInterface $responseFactory) {}

    #[GetMapping("/cookies")]
    public function cookies(): ResponseInterface
    {
        // 获取所有 cookies
        $cookies = $this->getRequest()->getCookieParams();

        return $this->json(['cookies' => $cookies]);
    }

    #[GetMapping("/session")]
    public function session(): ResponseInterface
    {
        $sessionId = $this->getRequest()->getCookieParams()['session_id'] ?? null;

        if (!$sessionId) {
            return $this->jsonWithStatus(['error' => 'No session'], 401);
        }

        return $this->json(['session_id' => $sessionId]);
    }

    private function jsonWithStatus(mixed $payload, int $code): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($code);
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
```

### 获取客户端信息

::: warning 优先使用框架内置的 `RemoteAddress::getClientIp()`
自行从 `X-Forwarded-For` 等 header 取客户端 IP 时，这些 header 的内容**可由
客户端伪造**。框架内置的
`kuiper\web\middleware\RemoteAddress::getClientIp()` 只有在 `REMOTE_ADDR`
命中 `application.web.trusted_proxies` 时才采信 `X-Forwarded-For`，并按
`trusted_proxy_hops` 限制剥离层数（默认 `1`），IP 限流键走的就是这条路径
（详见[中间件文档](/modules/web/middleware#可信代理跳数-trusted-proxy-hops)）。
下面的示例仅演示从请求对象读取信息的写法，生产代码请改用内置实现。
:::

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
class ClientInfoController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/client-info")]
    public function clientInfo(): ResponseInterface
    {
        $request = $this->getRequest();

        // 获取客户端 IP 地址
        $ip = $this->getClientIp($request);

        // 获取 User-Agent
        $userAgent = $request->getHeaderLine('User-Agent');

        return $this->json([
            'ip' => $ip,
            'user_agent' => $userAgent,
        ]);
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
            if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }

        return '0.0.0.0';
    }
}
```

## 响应对象

### ResponseInterface

响应对象实现了 `Psr\Http\Message\ResponseInterface` 接口。动作方法必须返回响应对象（或 `null`）：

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
class ResponseController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/simple")]
    public function simple(): ResponseInterface
    {
        $response = $this->getResponse();
        $response->getBody()->write('Simple response');

        return $response->withHeader('Content-Type', 'text/plain');
    }

    #[GetMapping("/json")]
    public function jsonAction(): ResponseInterface
    {
        return $this->json(['key' => 'value']);
    }

    #[GetMapping("/custom")]
    public function custom(): ResponseInterface
    {
        return $this->json(['data' => 'custom'])
            ->withHeader('X-Custom-Header', 'value');
    }
}
```

::: warning 注意
不存在 `JsonResponse` 类；`$this->json()` 是 `ControllerTrait` 提供的方法，返回 `ResponseInterface`。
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
class ResponseHeaderController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/download")]
    public function download(): ResponseInterface
    {
        $content = 'File content';

        $response = $this->getResponse();
        $response->getBody()->write($content);

        return $response
            ->withHeader('Content-Type', 'text/plain')
            ->withHeader('Content-Disposition', 'attachment; filename="file.txt"')
            ->withHeader('Content-Length', (string) strlen($content));
    }

    #[GetMapping("/cache")]
    public function cache(): ResponseInterface
    {
        $response = $this->getResponse();
        $response->getBody()->write(json_encode(['data' => 'cached'], JSON_THROW_ON_ERROR));

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'public, max-age=3600')
            ->withHeader('Expires', gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT');
    }
}
```

::: tip 直接创建响应对象
如需用容器里的工厂创建响应，注入 `Psr\Http\Message\ResponseFactoryInterface` 后调用 `createResponse($code, $reasonPhrase)` 即可。若直接 `new \Slim\Psr7\Response(...)`，注意参数顺序是 `(status, headers, body)`。
:::

### 设置响应状态码

`$this->json()` 固定返回 200。需要其它状态码时，用 `ResponseFactoryInterface::createResponse($code)` 创建响应、写入响应体并补上 `Content-Type` 头；重定向则调用 `$this->redirect()`：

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
        return $this->jsonWithStatus(['created' => true], 201);
    }

    #[GetMapping("/not-found")]
    public function notFound(): ResponseInterface
    {
        return $this->jsonWithStatus(['error' => 'Resource not found'], 404);
    }

    #[GetMapping("/error")]
    public function error(): ResponseInterface
    {
        return $this->jsonWithStatus(['error' => 'Server error'], 500);
    }

    #[GetMapping("/redirect")]
    public function redirectToTarget(): void
    {
        // redirect() 内部抛出 RedirectException，由框架转换为 302 响应
        // 它返回 void，不能写 return $this->redirect(...)
        $this->redirect('/target', 302);
    }

    private function jsonWithStatus(mixed $payload, int $code): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($code);
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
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
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class CookieSetController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/set-cookie")]
    public function setCookie(): ResponseInterface
    {
        $response = $this->getResponse();
        $response->getBody()->write('Cookie set');

        return $response->withAddedHeader(
            'Set-Cookie',
            'name=value; Path=/; HttpOnly; Secure; SameSite=Strict'
        );
    }

    #[GetMapping("/set-cookie-expire")]
    public function setCookieExpire(): ResponseInterface
    {
        $expireTime = time() + 3600;  // 1 小时后过期

        $response = $this->getResponse();
        $response->getBody()->write('Cookie set with expiration');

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
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class CookieReadController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/read-cookie")]
    public function readCookie(): ResponseInterface
    {
        $cookies = $this->getRequest()->getCookieParams();

        return $this->json([
            'session' => $cookies['session'] ?? null,
            'user' => $cookies['user'] ?? null,
        ]);
    }
}
```

### JSON 响应

返回 JSON 数据是 API 开发的常见需求。200 响应直接用 `$this->json()`；其它状态码用 `createResponse()`：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class JsonController extends AbstractController
{
    use ControllerTrait;

    public function __construct(private ResponseFactoryInterface $responseFactory) {}

    #[GetMapping("/api/users")]
    public function listUsers(): ResponseInterface
    {
        return $this->json([
            'data' => [
                ['id' => 1, 'name' => 'Alice'],
                ['id' => 2, 'name' => 'Bob'],
            ],
            'meta' => [
                'total' => 2,
                'page' => 1,
            ],
        ]);
    }

    #[PostMapping("/api/users")]
    public function createUser(): ResponseInterface
    {
        $data = (array) ($this->getRequest()->getParsedBody() ?? []);

        // 验证数据
        if (empty($data['name'])) {
            return $this->jsonWithStatus(['error' => 'Name is required'], 422);
        }

        // 创建用户
        $user = [
            'id' => 3,
            'name' => $data['name'],
        ];

        return $this->jsonWithStatus($user, 201);
    }

    #[GetMapping("/api/error")]
    public function error(): ResponseInterface
    {
        return $this->jsonWithStatus([
            'error' => 'Validation failed',
            'messages' => [
                'name' => 'Name is required',
                'email' => 'Email is invalid',
            ],
        ], 422);
    }

    private function jsonWithStatus(mixed $payload, int $code): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($code);
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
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
class ApiUserController extends AbstractController
{
    use ControllerTrait;

    public function __construct(
        private UserService $userService,
        private ValidatorService $validator,
        private ResponseFactoryInterface $responseFactory
    ) {}

    /**
     * 列出用户
     * GET /api/users
     */
    #[GetMapping("/api/users")]
    public function index(): ResponseInterface
    {
        $params = $this->getRequest()->getQueryParams();
        $page = (int) ($params['page'] ?? 1);
        $limit = (int) ($params['limit'] ?? 10);
        $search = (string) ($params['search'] ?? '');

        $users = $this->userService->paginate($page, $limit, $search);

        return $this->json([
            'data' => $users['items'],
            'meta' => [
                'total' => $users['total'],
                'page' => $page,
                'limit' => $limit,
            ],
        ]);
    }

    /**
     * 获取单个用户
     * GET /api/users/{id}
     */
    #[GetMapping("/api/users/{id}")]
    public function show(string $id): ResponseInterface
    {
        $user = $this->userService->find((int) $id);

        if ($user === null) {
            return $this->jsonWithStatus(['error' => 'User not found'], 404);
        }

        return $this->json($user);
    }

    /**
     * 创建用户
     * POST /api/users
     */
    #[PostMapping("/api/users")]
    public function create(): ResponseInterface
    {
        $data = (array) ($this->getRequest()->getParsedBody() ?? []);

        // 验证
        $errors = $this->validator->validate($data, [
            'name' => 'required|string|min:2',
            'email' => 'required|email',
            'password' => 'required|min:8',
        ]);

        if (!empty($errors)) {
            return $this->jsonWithStatus(['errors' => $errors], 422);
        }

        // 创建
        $user = $this->userService->create($data);

        return $this->jsonWithStatus($user, 201);
    }

    /**
     * 更新用户
     * PUT /api/users/{id}
     */
    #[PutMapping("/api/users/{id}")]
    public function update(string $id): ResponseInterface
    {
        $user = $this->userService->find((int) $id);

        if ($user === null) {
            return $this->jsonWithStatus(['error' => 'User not found'], 404);
        }

        $data = (array) ($this->getRequest()->getParsedBody() ?? []);

        // 验证
        $errors = $this->validator->validate($data, [
            'name' => 'sometimes|string|min:2',
            'email' => 'sometimes|email',
        ]);

        if (!empty($errors)) {
            return $this->jsonWithStatus(['errors' => $errors], 422);
        }

        // 更新
        $updated = $this->userService->update($user, $data);

        return $this->json($updated);
    }

    /**
     * 删除用户
     * DELETE /api/users/{id}
     */
    #[DeleteMapping("/api/users/{id}")]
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

## 最佳实践

### 1. 始终验证输入

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\service\OrderService;
use App\service\ValidatorService;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\PostMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

// ✅ 好的做法：先验证，再处理
#[Controller]
class GoodSubmitController extends AbstractController
{
    use ControllerTrait;

    public function __construct(
        private ValidatorService $validator,
        private OrderService $service,
        private ResponseFactoryInterface $responseFactory
    ) {}

    #[PostMapping("/submit")]
    public function submit(): ResponseInterface
    {
        $data = (array) ($this->getRequest()->getParsedBody() ?? []);

        $errors = $this->validator->validate($data, []);
        if (!empty($errors)) {
            return $this->jsonWithStatus(['errors' => $errors], 422);
        }

        // 处理数据
        $this->service->process($data);

        return $this->json(['success' => true]);
    }

    private function jsonWithStatus(mixed $payload, int $code): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($code);
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
```

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\service\OrderService;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\PostMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

// ❌ 不好的做法：直接使用未验证的数据
#[Controller]
class BadSubmitController extends AbstractController
{
    use ControllerTrait;

    public function __construct(private OrderService $service) {}

    #[PostMapping("/submit")]
    public function submit(): ResponseInterface
    {
        $data = (array) ($this->getRequest()->getParsedBody() ?? []);

        // 直接使用数据，不验证
        $this->service->process($data);

        return $this->json(['success' => true]);
    }
}
```

### 2. 使用适当的 HTTP 状态码

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

class StatusCodeExampleController extends AbstractController
{
    use ControllerTrait;

    public function __construct(private ResponseFactoryInterface $responseFactory) {}

    public function handle(?array $user, array $errors): ResponseInterface
    {
        // ✅ 好的做法
        if ($user === null) {
            return $this->jsonWithStatus(['error' => 'Not found'], 404);
        }

        if (!empty($errors)) {
            return $this->jsonWithStatus(['errors' => $errors], 422);
        }

        return $this->json($user);
    }

    public function badExample(?array $user): ResponseInterface
    {
        // ❌ 不好的做法：资源不存在却返回 200
        return $this->jsonWithStatus(['error' => 'Not found'], 200);
    }

    private function jsonWithStatus(mixed $payload, int $code): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($code);
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
```

### 3. 统一响应格式

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

class UniformResponseController extends AbstractController
{
    use ControllerTrait;

    public function __construct(private ResponseFactoryInterface $responseFactory) {}

    // ✅ 好的做法：统一的响应格式
    public function success(mixed $data): ResponseInterface
    {
        return $this->json([
            'success' => true,
            'data' => $data,
            'meta' => ['page' => 1],
        ]);
    }

    // 错误响应
    public function error(string $message, array $errors = []): ResponseInterface
    {
        return $this->jsonWithStatus([
            'success' => false,
            'error' => $message,
            'errors' => $errors,
        ], 400);
    }

    private function jsonWithStatus(mixed $payload, int $code): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($code);
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
```

### 4. 分离业务逻辑

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\service\OrderService;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\PostMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

// ✅ 好的做法：控制器只处理 HTTP，业务逻辑在 Service 中
#[Controller]
class CreateOrderController extends AbstractController
{
    use ControllerTrait;

    public function __construct(
        private OrderService $orderService,
        private ResponseFactoryInterface $responseFactory
    ) {}

    #[PostMapping("/orders")]
    public function createOrder(): ResponseInterface
    {
        $data = (array) ($this->getRequest()->getParsedBody() ?? []);
        $order = $this->orderService->create($data);

        return $this->jsonWithStatus($order, 201);
    }

    private function jsonWithStatus(mixed $payload, int $code): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($code);
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
```

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\PostMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

// ❌ 不好的做法：控制器包含业务逻辑
#[Controller]
class FatOrderController extends AbstractController
{
    use ControllerTrait;

    #[PostMapping("/orders")]
    public function createOrder(): ResponseInterface
    {
        $data = (array) ($this->getRequest()->getParsedBody() ?? []);

        // 大量业务逻辑
        $order = new Order();
        $order->setUser($this->userRepository->find($data['user_id']));
        // ...

        return $this->json(['id' => 1]);
    }
}
```

## 下一步

- 学习[视图集成](views.md)以渲染 HTML 页面
- 查看[错误处理](error-handling.md)以处理异常
- 了解[测试](testing.md)以编写测试用例
