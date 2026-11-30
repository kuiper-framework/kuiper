# 错误处理

良好的错误处理机制是 Web 应用的重要组成部分。Kuiper Web 模块提供了灵活的异常处理系统，支持全局和路由级别的错误处理。

## 错误处理机制

### 异常处理流程

```
异常抛出 → 中间件捕获 → 错误处理器 → 错误响应
                                    ↓
                            日志记录（可选）
```

### 默认错误处理

框架默认捕获所有异常并返回适当的 HTTP 响应：

| 异常类型 | HTTP 状态码 | 说明 |
|---------|------------|------|
| `HttpUnauthorizedException` | 401 | 未认证 |
| `HttpForbiddenException` | 403 | 无权限 |
| `HttpNotFoundException` | 404 | 资源不存在 |
| `HttpRequestException` | 400 | 请求错误 |
| `HttpRateLimitExceededException` | 429 | 速率限制 |
| `Throwable` | 500 | 服务器错误 |

## 使用 ErrorHandler 属性

### 基本使用

使用 `#[ErrorHandler]` 属性为控制器或方法添加错误处理：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\exception\ValidationException;
use App\exception\NotFoundException;
use kuiper\web\attribute\ErrorHandler;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]
#[ErrorHandler(ValidationException::class)]
class UserController
{
    /**
     * 处理验证异常
     */
    public function onValidationException(ValidationException $e): array
    {
        return [
            'error' => 'Validation failed',
            'messages' => $e->getErrors(),
        ], 422;
    }

    /**
     * 处理未找到异常
     */
    #[ErrorHandler(NotFoundException::class)]
    #[GetMapping("/users/{id}")]
    public function show(int $id): array
    {
        // 如果抛出 NotFoundException，会被下面的方法处理
        $user = $this->userService->find($id);

        if (!$user) {
            throw new NotFoundException("User not found");
        }

        return $user;
    }

    public function onNotFoundException(NotFoundException $e): array
    {
        return [
            'error' => $e->getMessage(),
        ], 404;
    }
}
```

### 多个异常类型

一个错误处理方法可以处理多个异常类型：

```php
<?php
#[Controller]
#[ErrorHandler([
    ValidationException::class,
    BadRequestException::class,
])]
class FormController
{
    public function onException(\Exception $e): array
    {
        if ($e instanceof ValidationException) {
            return [
                'error' => 'validation',
                'messages' => $e->getErrors(),
            ], 422;
        }

        if ($e instanceof BadRequestException) {
            return [
                'error' => 'bad_request',
                'message' => $e->getMessage(),
            ], 400;
        }
    }
}
```

## 自定义异常

### 创建 HTTP 异常

创建继承 HTTP 异常基类的自定义异常：

```php
<?php
declare(strict_types=1);

namespace App\exception;

use Slim\Exception\HttpException;

class UserNotFoundException extends HttpException
{
    public function __construct(int $userId)
    {
        parent::__construct(
            404,
            "User with ID {$userId} not found"
        );
    }
}
```

### 创建业务异常

创建业务逻辑异常：

```php
<?php
declare(strict_types=1);

namespace App\exception;

use InvalidArgumentException;

class ValidationException extends InvalidArgumentException
{
    private array $errors;

    public function __construct(array $errors)
    {
        parent::__construct('Validation failed');
        $this->errors = $errors;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}
```

### 使用自定义异常

```php
<?php
#[Controller]
class UserController
{
    #[GetMapping("/users/{id}")]
    public function show(int $id): array
    {
        $user = $this->userService->find($id);

        if (!$user) {
            throw new UserNotFoundException($id);
        }

        return $user;
    }

    #[PostMapping("/users")]
    public function create(ServerRequestInterface $request): array
    {
        $data = $request->getParsedBody();

        $errors = $this->validator->validate($data, [
            'name' => 'required',
            'email' => 'required|email',
        ]);

        if (!empty($errors)) {
            throw new ValidationException($errors);
        }

        return $this->userService->create($data);
    }
}
```

## 全局错误处理

### 创建全局错误处理器

```php
<?php
declare(strict_types=1);

namespace App\handler;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;
use Throwable;

class GlobalErrorHandler
{
    public function __construct(
        private LoggerInterface $logger
    ) {}

    public function __invoke(
        ServerRequestInterface $request,
        Throwable $exception,
        bool $displayErrorDetails,
        bool $logErrors,
        bool $logErrorDetails
    ): ResponseInterface {
        // 记录异常
        $this->logger->error('Exception occurred', [
            'exception' => get_class($exception),
            'message' => $exception->getMessage(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ]);

        // 处理特定异常
        if ($exception instanceof HttpNotFoundException) {
            return new JsonResponse(
                ['error' => 'Not found'],
                404
            );
        }

        // 返回通用错误响应
        return new JsonResponse(
            [
                'error' => 'Internal server error',
                'message' => $displayErrorDetails ? $exception->getMessage() : null,
            ],
            500
        );
    }
}
```

### 注册全局错误处理器

```php
<?php
// src/container.php
#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function errorMiddleware(): array
    {
        return [
            'web' => [
                'error_handler' => App\handler\GlobalErrorHandler::class,
            ],
        ];
    }
}
```

## 错误响应格式

### JSON API 错误响应

```php
<?php
#[Controller]
class ApiController
{
    public function onException(\Exception $e): array
    {
        return [
            'success' => false,
            'error' => [
                'type' => get_class($e),
                'message' => $e->getMessage(),
            ],
        ], $this->getErrorCode($e);
    }

    private function getErrorCode(\Exception $e): int
    {
        if ($e instanceof HttpException) {
            return $e->getCode();
        }

        if ($e instanceof ValidationException) {
            return 422;
        }

        return 500;
    }
}
```

### HTML 错误页面

```php
<?php
#[Controller]
class WebController
{
    public function onException(\Exception $e): string
    {
        $statusCode = $this->getStatusCode($e);
        $viewName = "errors/{$statusCode}";

        return $this->view->render($viewName, [
            'exception' => $e,
            'message' => $e->getMessage(),
        ]);
    }

    private function getStatusCode(\Exception $e): int
    {
        if ($e instanceof HttpException) {
            return $e->getCode();
        }

        return 500;
    }
}
```

### 创建错误页面模板

```php
<!-- views/errors/404.php -->
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <title>页面未找到</title>
</head>
<body>
    <h1>404 - 页面未找到</h1>
    <p><?= $this->e($message) ?></p>
    <a href="/">返回首页</a>
</body>
</html>

<!-- views/errors/500.php -->
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <title>服务器错误</title>
</head>
<body>
    <h1>500 - 服务器错误</h1>
    <p>抱歉，服务器出现了问题。请稍后再试。</p>
</body>
</html>
```

## 开发环境错误处理

### 调试模式

在开发环境中启用详细错误信息：

```php
// src/config.php
return [
    'application' => [
        'debug' => env('APP_DEBUG', false),  // 生产环境设置为 false
    ],
];
```

### 错误详情页面

开发环境显示详细错误信息：

```php
<?php
class DevelopmentErrorHandler
{
    public function __invoke(
        ServerRequestInterface $request,
        Throwable $exception,
        bool $displayErrorDetails
    ): ResponseInterface {
        if ($displayErrorDetails) {
            // 显示详细错误信息
            return $this->renderErrorPage($exception);
        }

        // 显示通用错误信息
        return new JsonResponse(
            ['error' => 'Internal server error'],
            500
        );
    }

    private function renderErrorPage(Throwable $exception): ResponseInterface
    {
        $trace = $exception->getTraceAsString();

        return new Response(
            $this->render('errors/debug', [
                'exception' => $exception,
                'trace' => $trace,
            ]),
            500,
            ['Content-Type' => 'text/html']
        );
    }
}
```

## 错误日志记录

### 集成日志记录

```php
<?php
class LoggingErrorHandler
{
    public function __construct(
        private LoggerInterface $logger
    ) {}

    public function __invoke(
        ServerRequestInterface $request,
        Throwable $exception
    ): ResponseInterface {
        // 记录异常信息
        $context = [
            'exception' => get_class($exception),
            'message' => $exception->getMessage(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'trace' => $exception->getTraceAsString(),
            'request' => [
                'method' => $request->getMethod(),
                'uri' => (string) $request->getUri(),
                'ip' => $request->getServerParams()['REMOTE_ADDR'] ?? 'unknown',
            ],
        ];

        // 根据严重性记录不同级别
        if ($exception instanceof HttpException && $exception->getCode() < 500) {
            $this->logger->warning('Request failed', $context);
        } else {
            $this->logger->error('Exception occurred', $context);
        }

        // 返回错误响应
        return $this->createErrorResponse($exception);
    }

    private function createErrorResponse(Throwable $exception): ResponseInterface
    {
        $statusCode = $exception instanceof HttpException
            ? $exception->getCode()
            : 500;

        return new JsonResponse(
            [
                'error' => $this->isDebug() ? $exception->getMessage() : 'An error occurred',
            ],
            $statusCode
        );
    }

    private function isDebug(): bool
    {
        return env('APP_DEBUG', false);
    }
}
```

## 完整示例

下面是一个完整的错误处理示例：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\exception\UserNotFoundException;
use App\exception\ValidationException;
use App\service\UserService;
use App\service\ValidatorService;
use Psr\Http\Message\ServerRequestInterface;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\ErrorHandler;

#[Controller]
#[ErrorHandler(UserNotFoundException::class)]
#[ErrorHandler(ValidationException::class)]
class UserController
{
    public function __construct(
        private UserService $userService,
        private ValidatorService $validator
    ) {}

    /**
     * 处理用户未找到异常
     */
    public function onUserNotFoundException(UserNotFoundException $e): array
    {
        return [
            'success' => false,
            'error' => [
                'type' => 'user_not_found',
                'message' => $e->getMessage(),
            ],
        ], 404;
    }

    /**
     * 处理验证异常
     */
    public function onValidationException(ValidationException $e): array
    {
        return [
            'success' => false,
            'error' => [
                'type' => 'validation_error',
                'messages' => $e->getErrors(),
            ],
        ], 422;
    }

    /**
     * 获取用户
     */
    #[GetMapping("/api/users/{id}")]
    public function show(int $id): array
    {
        $user = $this->userService->find($id);

        if (!$user) {
            throw new UserNotFoundException(
                "User with ID {$id} not found"
            );
        }

        return [
            'success' => true,
            'data' => $user,
        ];
    }

    /**
     * 创建用户
     */
    #[PostMapping("/api/users")]
    public function create(ServerRequestInterface $request): array
    {
        $data = $request->getParsedBody();

        // 验证数据
        $errors = $this->validator->validate($data, [
            'name' => 'required|string|min:2',
            'email' => 'required|email|unique:users',
            'password' => 'required|min:8',
        ]);

        if (!empty($errors)) {
            throw new ValidationException($errors);
        }

        // 创建用户
        $user = $this->userService->create($data);

        return [
            'success' => true,
            'data' => $user,
        ], 201;
    }

    /**
     * 处理所有其他异常
     */
    #[ErrorHandler(\Throwable::class)]
    public function onThrowable(\Throwable $e): array
    {
        // 生产环境不暴露详细错误信息
        if (!env('APP_DEBUG', false)) {
            return [
                'success' => false,
                'error' => 'Internal server error',
            ], 500;
        }

        // 开发环境显示详细错误信息
        return [
            'success' => false,
            'error' => [
                'type' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ],
        ], 500;
    }
}
```

## 错误处理最佳实践

### 1. 使用语义化异常

```php
<?php
// ✅ 好的做法：使用有意义的异常类
throw new UserNotFoundException($userId);
throw new InsufficientFundsException($amount, $balance);
throw new InvalidTokenException($token);

// ❌ 不好的做法：使用通用异常
throw new \RuntimeException("User not found");
throw new \Exception("Invalid token");
```

### 2. 提供有用的错误信息

```php
<?php
// ✅ 好的做法：包含上下文信息
throw new UserNotFoundException(
    "User with ID {$userId} not found in organization {$orgId}"
);

// ❌ 不好的做法：模糊的错误信息
throw new \Exception("Not found");
```

### 3. 区分客户端错误和服务端错误

```php
<?php
// 客户端错误（4xx）
if (!$user) {
    throw new UserNotFoundException($userId);  // 404
}

if (!$this->validator->isValid($data)) {
    throw new ValidationException($errors);  // 422
}

// 服务端错误（5xx）
try {
    $result = $this->externalApi->call($data);
} catch (\Exception $e) {
    $this->logger->error('External API failed', ['exception' => $e]);
    throw new ServiceUnavailableException();  // 503
}
```

### 4. 记录异常但不暴露敏感信息

```php
<?php
// ✅ 好的做法：记录详细信息，返回模糊信息
try {
    $this->processPayment($data);
} catch (\Exception $e) {
    $this->logger->error('Payment failed', [
        'exception' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
    ]);

    throw new PaymentFailedException('Payment processing failed');
}

// ❌ 不好的做法：直接暴露内部错误
throw new \Exception("Payment gateway timeout: " . $e->getMessage());
```

### 5. 使用适当的 HTTP 状态码

```php
<?php
// 常用状态码
400 Bad Request              // 请求参数错误
401 Unauthorized              // 未认证
403 Forbidden                 // 无权限
404 Not Found                 // 资源不存在
422 Unprocessable Entity      // 验证失败
429 Too Many Requests         // 速率限制
500 Internal Server Error     // 服务器错误
503 Service Unavailable       // 服务不可用
```

## 故障排查

### 异常未被捕获

**问题**: 抛出的异常没有被错误处理器捕获

**解决方案**:
```bash
# 检查异常类型是否正确注册
# 确认错误处理器方法名称正确（on + Exception 类名）
# 验证异常继承关系
```

### 错误响应格式不正确

**问题**: 返回的错误响应格式不符合预期

**解决方案**:
```php
// 确保错误处理方法返回正确的类型
public function onException(\Exception $e): array  // 返回数组
{
    return ['error' => 'message'], 400;  // 返回数组
}

// 或者
public function onException(\Exception $e): ResponseInterface
{
    return new JsonResponse(['error' => 'message'], 400);
}
```

## 下一步

- 学习[测试](testing.md)以编写测试用例
- 查看[请求响应](request-response.md)以深入理解 HTTP 消息
- 了解[中间件](middleware.md)以添加横切关注点
