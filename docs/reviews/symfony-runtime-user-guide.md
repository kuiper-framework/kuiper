# Symfony Runtime 实战指南

## 目录

- [1. 快速开始](#1-快速开始)
- [2. 常见使用场景](#2-常见使用场景)
- [3. 自定义 Runtime 实战](#3-自定义-runtime-实战)
- [4. 最佳实践](#4-最佳实践)
- [5. 常见问题](#5-常见问题)

---

## 1. 快速开始

### 1.1 什么是 Symfony Runtime

Symfony Runtime 是一个应用启动器，它让你的应用代码与运行环境解耦。

**传统方式 vs Runtime 方式：**

```php
// ❌ 传统方式 - 耦合了全局状态
<?php
require_once __DIR__.'/../vendor/autoload.php';

$request = Request::createFromGlobals();  // 依赖 $_SERVER
$app = new App();
$response = $app->handle($request);
$response->send();

// ✅ Runtime 方式 - 解耦全局状态
<?php
require_once __DIR__.'/../vendor/autoload_runtime.php';

return function (Request $request) {
    return new Response('Hello!');
};
```

### 1.2 基本使用

**步骤 1：安装**

```bash
composer require symfony/runtime
```

**步骤 2：创建入口文件**

```php
// public/index.php
<?php

require_once __DIR__.'/../vendor/autoload_runtime.php';

return function () {
    return new Response('Hello World!');
};
```

**步骤 3：运行**

```bash
php public/index.php
```

就这么简单！Runtime 会自动：
- 创建 Request 对象
- 调用你的应用
- 发送 Response
- 处理错误

---

## 2. 常见使用场景

### 场景 1：PSR-7 中间件应用

**问题**：你想使用 PSR-7 和 PSR-15 标准构建中间件应用。

**解决方案**：使用 `runtime/psr-nyholm` 包

```bash
composer require runtime/psr-nyholm
```

```php
// public/index.php
<?php

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

require_once __DIR__.'/../vendor/autoload_runtime.php';

// 方式 1：返回 RequestHandler
return function (ServerRequestInterface $request) {
    return new class implements RequestHandlerInterface {
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            return new \Nyholm\Psr7\Response(200, [], 'Hello PSR-7!');
        }
    };
};

// 方式 2：返回 Response
// return function (ServerRequestInterface $request) {
//     return new \Nyholm\Psr7\Response(200, [], 'Hello!');
// };
```

**工作原理**：
- Runtime 检测到应用实现了 `RequestHandlerInterface`
- 自动使用 `runtime/psr-nyholm` 提供的 Runtime
- 从全局变量创建 PSR-7 ServerRequest
- 调用应用的 handle 方法
- 发送 PSR-7 Response

### 场景 2：添加自定义配置

**问题**：你想在 Runtime 中添加自定义配置选项。

**解决方案**：创建自定义 Runtime 类

```php
// src/Runtime/AppRuntime.php
<?php

namespace App\Runtime;

use Symfony\Component\Runtime\SymfonyRuntime;

class AppRuntime extends SymfonyRuntime
{
    public function __construct(array $options = [])
    {
        // 添加默认配置
        $options += [
            'app_name' => 'MyApp',
            'app_version' => '1.0.0',
            'timezone' => 'Asia/Shanghai',
        ];

        parent::__construct($options);

        // 应用配置
        $this->applyConfig();
    }

    private function applyConfig(): void
    {
        date_default_timezone_set($this->options['timezone']);
    }
}
```

**配置使用**：

```json
// composer.json
{
    "extra": {
        "runtime": {
            "class": "App\\Runtime\\AppRuntime",
            "app_name": "MyApp",
            "timezone": "Asia/Shanghai"
        }
    }
}
```

```bash
composer dump-autoload
```

### 场景 3：切换运行环境

**问题**：同一套代码需要在不同环境中运行（开发、测试、生产）。

**解决方案**：使用环境变量 + Runtime

```php
// src/Runtime/AppRuntime.php
<?php

namespace App\Runtime;

use Symfony\Component\Runtime\SymfonyRuntime;

class AppRuntime extends SymfonyRuntime
{
    public function __construct(array $options = [])
    {
        parent::__construct($options);

        // 根据环境配置应用
        $env = $options['env'] ?? 'dev';

        if ($env === 'production') {
            $this->configureProduction();
        } elseif ($env === 'development') {
            $this->configureDevelopment();
        }
    }

    private function configureProduction(): void
    {
        ini_set('display_errors', '0');
        error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
    }

    private function configureDevelopment(): void
    {
        ini_set('display_errors', '1');
        error_reporting(E_ALL);
    }
}
```

**环境变量配置**：

```bash
# .env
APP_ENV=development

# .env.production
APP_ENV=production
```

### 场景 4：集成容器

**问题**：你想使用依赖注入容器来管理应用。

**解决方案**：在 Runtime 中集成容器

```php
// src/Runtime/AppRuntime.php
<?php

namespace App\Runtime;

use Psr\Container\ContainerInterface;
use Symfony\Component\Runtime\SymfonyRuntime;

class AppRuntime extends SymfonyRuntime
{
    private ?ContainerInterface $container = null;

    public function getResolver(callable $callable, ?\ReflectionFunction $reflector = null): ResolverInterface
    {
        // 创建容器
        if (null === $this->container) {
            $this->container = $this->createContainer();
        }

        return parent::getResolver($callable, $reflector);
    }

    private function createContainer(): ContainerInterface
    {
        $builder = new \DI\ContainerBuilder();
        $builder->addDefinitions($this->options['container_config'] ?? []);
        return $builder->build();
    }
}
```

**使用**：

```php
// public/index.php
<?php

use Psr\Container\ContainerInterface;

require_once __DIR__.'/../vendor/autoload_runtime.php';

return function (ContainerInterface $container) {
    // 从容器中获取应用
    return $container->get(App\Http\Kernel::class);
};
```

---

## 3. 自定义 Runtime 实战

### 3.1 完整示例：支持 PSR-7 的应用

**目标**：创建一个完整的支持 PSR-7 的应用。

**步骤 1：创建项目结构**

```
project/
├── public/
│   └── index.php
├── src/
│   ├── Runtime/
│   │   └── Psr7Runtime.php
│   ├── Controller/
│   │   └── HomeController.php
│   └── Middleware/
│       └── AuthenticationMiddleware.php
├── composer.json
└── .env
```

**步骤 2：安装依赖**

```bash
composer require symfony/runtime
composer require runtime/psr-nyholm nyholm/psr7 nyholm/psr7-server
```

**步骤 3：创建自定义 Runtime**

```php
// src/Runtime/Psr7Runtime.php
<?php

declare(strict_types=1);

namespace App\Runtime;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\Runtime\GenericRuntime;
use Symfony\Component\Runtime\RunnerInterface;

class Psr7Runtime extends GenericRuntime
{
    private ?ServerRequestCreator $requestCreator = null;

    public function getRunner(?object $application): RunnerInterface
    {
        // 支持 RequestHandlerInterface
        if ($application instanceof RequestHandlerInterface) {
            return new Psr7Runner($application, $this->createRequest());
        }

        // 支持 ResponseInterface
        if ($application instanceof ResponseInterface) {
            return new Psr7Runner($application);
        }

        return parent::getRunner($application);
    }

    protected function getArgument(\ReflectionParameter $parameter, ?string $type): mixed
    {
        // 自动注入 ServerRequestInterface
        if (ServerRequestInterface::class === $type) {
            return $this->createRequest();
        }

        return parent::getArgument($parameter, $type);
    }

    private function createRequest(): ServerRequestInterface
    {
        if (null === $this->requestCreator) {
            $psr17Factory = new Psr17Factory();
            $this->requestCreator = new ServerRequestCreator(
                $psr17Factory,
                $psr17Factory,
                $psr17Factory,
                $psr17Factory
            );
        }

        return $this->requestCreator->fromGlobals();
    }
}
```

**步骤 4：创建 Runner**

```php
// src/Runtime/Psr7Runner.php
<?php

declare(strict_types=1);

namespace App\Runtime;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\Runtime\RunnerInterface;

class Psr7Runner implements RunnerInterface
{
    private ?RequestHandlerInterface $handler = null;
    private ?ResponseInterface $response = null;
    private ?ServerRequestInterface $request = null;

    public function __construct(
        RequestHandlerInterface|ResponseInterface $application,
        ?ServerRequestInterface $request = null
    ) {
        if ($application instanceof RequestHandlerInterface) {
            $this->handler = $application;
            $this->request = $request;
        } else {
            $this->response = $application;
        }
    }

    public function run(): int
    {
        // 如果是 RequestHandler，处理请求
        if (null === $this->response) {
            $this->response = $this->handler->handle($this->request);
        }

        // 发送响应
        $this->emitResponse($this->response);

        return 0;
    }

    private function emitResponse(ResponseInterface $response): void
    {
        if (headers_sent()) {
            throw new \RuntimeException('Headers already sent');
        }

        // 发送状态行
        header(sprintf(
            'HTTP/%s %d%s',
            $response->getProtocolVersion(),
            $response->getStatusCode(),
            $response->getReasonPhrase() ? ' ' . $response->getReasonPhrase() : ''
        ), true, $response->getStatusCode());

        // 发送头信息
        foreach ($response->getHeaders() as $name => $values) {
            $first = true;
            foreach ($values as $value) {
                header(sprintf('%s: %s', $name, $value), $first);
                $first = false;
            }
        }

        // 发送 body
        echo $response->getBody();
    }
}
```

**步骤 5：创建中间件**

```php
// src/Middleware/AuthenticationMiddleware.php
<?php

declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class AuthenticationMiddleware implements MiddlewareInterface
{
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        // 检查认证
        $token = $request->getHeaderLine('Authorization');

        if (!$this->isValidToken($token)) {
            return new \Nyholm\Psr7\Response(401, [], 'Unauthorized');
        }

        // 传递给下一个中间件
        return $handler->handle($request);
    }

    private function isValidToken(string $token): bool
    {
        return !empty($token);
    }
}
```

**步骤 6：创建应用**

```php
// public/index.php
<?php

declare(strict_types=1);

use App\Middleware\AuthenticationMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

require_once __DIR__.'/../vendor/autoload_runtime.php';

return function (ServerRequestInterface $request) {
    // 创建中间件管道
    $middleware = new AuthenticationMiddleware();

    // 创建应用
    $app = new class implements RequestHandlerInterface {
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            $name = $request->getQueryParams()['name'] ?? 'World';

            return new \Nyholm\Psr7\Response(
                200,
                ['Content-Type' => 'text/plain'],
                "Hello, {$name}!"
            );
        }
    };

    // 使用中间件包装应用
    return new class ($middleware, $app) implements RequestHandlerInterface {
        private $middleware;
        private $app;

        public function __construct(
            MiddlewareInterface $middleware,
            RequestHandlerInterface $app
        ) {
            $this->middleware = $middleware;
            $this->app = $app;
        }

        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            return $this->middleware->process($request, $this->app);
        }
    };
};
```

**步骤 7：配置 Runtime**

```json
// composer.json
{
    "require": {
        "symfony/runtime": "^7.0",
        "runtime/psr-nyholm": "dev-main",
        "nyholm/psr7": "^1.3",
        "nyholm/psr7-server": "^1.0"
    },
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    }
}
```

```bash
composer dump-autoload
```

**步骤 8：测试**

```bash
php public/index.php

# 带 Query 参数
curl "http://localhost:8000/?name=Symfony"

# 带 Authorization 头
curl -H "Authorization: Bearer token123" "http://localhost:8000/"
```

### 3.2 集成到 Kuiper 框架

Kuiper 框架已经集成了 Symfony Runtime，可以直接使用。

**基本使用**：

```php
// demo/public/index.php
<?php

use kuiper\Application;
use Psr\Http\Server\RequestHandlerInterface;

if (!defined('APP_PATH')) {
    function createContainer(): \Psr\Container\ContainerInterface
    {
        return Application::create([
            'application' => [
                'config_file' => APP_PATH . '/demo/src/config.php',
                'container_config' => APP_PATH . '/demo/src/container.php',
            ]
        ])->getContainer();
    }

    define('APP_PATH', dirname(__DIR__, 2));
    require_once APP_PATH . '/vendor/autoload_runtime.php';
}

return function () {
    return createContainer()->get(RequestHandlerInterface::class);
};
```

**自定义 Runtime 扩展**：

```php
// src/Runtime/KuiperRuntime.php
<?php

declare(strict_types=1);

namespace App\Runtime;

use kuiper\Application;
use Psr\Container\ContainerInterface;
use Symfony\Component\Runtime\SymfonyRuntime;

class KuiperRuntime extends SymfonyRuntime
{
    private ?ContainerInterface $container = null;

    public function getRunner(?object $application): RunnerInterface
    {
        // 确保容器已创建
        if (null === $this->container) {
            $this->container = $this->createKuiperContainer();
        }

        // 注入容器到应用
        if ($application instanceof ContainerAwareInterface) {
            $application->setContainer($this->container);
        }

        return parent::getRunner($application);
    }

    private function createKuiperContainer(): ContainerInterface
    {
        return Application::create([
            'application' => [
                'config_file' => APP_PATH . '/src/config.php',
                'container_config' => APP_PATH . '/src/container.php',
            ]
        ])->getContainer();
    }
}
```

---

## 4. 最佳实践

### 4.1 配置管理

**✅ 推荐：分层配置**

```json
// composer.json - 固定配置
{
    "extra": {
        "runtime": {
            "class": "App\\Runtime\\AppRuntime",
            "prod_envs": ["prod", "production"],
            "test_envs": ["test", "test"]
        }
    }
}
```

```bash
# .env - 环境特定配置
APP_ENV=development
APP_DEBUG=true
TIMEZONE=Asia/Shanghai

# .env.production
APP_ENV=production
APP_DEBUG=false
TIMEZONE=Asia/Shanghai
```

**❌ 避免：硬编码环境配置**

```php
// 不推荐
class AppRuntime extends SymfonyRuntime
{
    public function __construct(array $options = [])
    {
        $options['env'] = 'production'; // 硬编码
        $options['debug'] = false;      // 硬编码
        parent::__construct($options);
    }
}
```

### 4.2 Runtime 类设计

**✅ 推荐：单一职责**

```php
// 推荐：每个 Runtime 负责一个特定的功能
class Psr7Runtime extends GenericRuntime
{
    // 只处理 PSR-7 相关的逻辑
}

class SwooleRuntime extends SymfonyRuntime
{
    // 只处理 Swoole 相关的逻辑
}
```

**❌ 避免：万能 Runtime**

```php
// 不推荐：一个 Runtime 处理所有事情
class UniversalRuntime extends SymfonyRuntime
{
    public function getRunner(?object $application): RunnerInterface
    {
        if ($application instanceof Psr7Handler) { /* ... */ }
        if ($application instanceof SwooleHandler) { /* ... */ }
        if ($application instanceof LaravelHandler) { /* ... */ }
        if ($application instanceof SymfonyHandler) { /* ... */ }
        // ... 太多职责
    }
}
```

### 4.3 错误处理

**✅ 推荐：统一的错误处理**

```php
class AppRuntime extends SymfonyRuntime
{
    protected function getErrorHandler(\ReflectionFunction $reflector): ?object
    {
        $debug = $this->options['debug'] ?? false;

        if ($debug) {
            return new \Symfony\Component\ErrorHandler\ErrorHandler();
        }

        return new ProductionErrorHandler();
    }
}

class ProductionErrorHandler
{
    public static function register(): void
    {
        set_error_handler([$this, 'handleError']);
        set_exception_handler([$this, 'handleException']);
    }

    public function handleError(int $errno, string $errstr, string $errfile, int $errline): bool
    {
        // 记录错误到日志
        error_log("Error: {$errstr} in {$errfile}:{$errline}");
        return false;
    }

    public function handleException(\Throwable $exception): void
    {
        // 记录异常
        error_log("Exception: " . $exception->getMessage());

        // 显示友好的错误页面
        http_response_code(500);
        echo json_encode(['error' => 'Internal Server Error']);
    }
}
```

### 4.4 性能优化

**✅ 推荐：生产环境优化**

```php
class ProductionRuntime extends SymfonyRuntime
{
    public function __construct(array $options = [])
    {
        // 强制启用优化
        $options['debug'] = false;
        $options['env'] = 'prod';

        parent::__construct($options);

        // 优化 PHP 配置
        $this->optimizePhp();
    }

    private function optimizePhp(): void
    {
        // 禁用错误显示
        ini_set('display_errors', '0');
        ini_set('display_startup_errors', '0');

        // 设置时区
        date_default_timezone_set($this->options['timezone'] ?? 'UTC');

        // 启用 OPcache（如果可用）
        if (function_exists('opcache_enable')) {
            opcache_enable();
        }
    }
}
```

**配置使用**：

```json
// composer.json
{
    "extra": {
        "runtime": {
            "class": "App\\Runtime\\ProductionRuntime"
        }
    }
}
```

---

## 5. 常见问题

### 5.1 Runtime 类没有被加载

**问题**：自定义的 Runtime 类没有被使用。

**原因**：
1. 没有运行 `composer dump-autoload`
2. `composer.json` 中的 `extra.runtime.class` 配置错误
3. 类的命名空间错误

**解决方案**：

```bash
# 1. 清除缓存
composer clear-cache

# 2. 重新生成 autoload
composer dump-autoload

# 3. 验证生成的文件
cat vendor/autoload_runtime.php
```

### 5.2 自动发现不工作

**问题**：创建了代理类，但自动发现不工作。

**原因**：
1. 代理类的命名空间不符合规则
2. 代理类的类名不正确
3. autoload 配置错误

**检查清单**：

```php
// 1. 检查命名空间
// 代理类必须是：Symfony\Runtime\{Type}Runtime
namespace Symfony\Runtime\Psr\Http\Server;

// 2. 检查类名
// 必须与接口名对应：RequestHandlerInterface → RequestHandlerInterfaceRuntime
class RequestHandlerInterfaceRuntime extends \Runtime\PsrNyholm\Runtime
{
    // 空实现
}

// 3. 检查 composer.json autoload
{
    "autoload": {
        "psr-4": {
            "Symfony\\Runtime\\Psr\\Http\\": "runtime/"
        }
    }
}

// 4. 运行 composer dump-autoload
composer dump-autoload

// 5. 验证类是否存在
php -r "var_dump(class_exists('Symfony\Runtime\Psr\Http\Server\RequestHandlerInterfaceRuntime'));"
```

### 5.3 环境变量不生效

**问题**：设置了环境变量，但没有生效。

**原因**：
1. PHP 版本低于 8.1
2. Web 服务器没有传递环境变量
3. .env 文件没有被加载

**解决方案**：

```bash
# 1. 检查 PHP 版本
php -v  # 需要 >= 8.1

# 2. 检查环境变量
php -r "var_dump($_ENV['APP_ENV'] ?? 'not set');"

# 3. 确保 .env 文件在正确位置
ls -la .env

# 4. 检查 dotenv 是否被禁用
# composer.json
{
    "extra": {
        "runtime": {
            "disable_dotenv": false  // 确保为 false
        }
    }
}
```

### 5.4 性能问题

**问题**：应用运行很慢。

**原因**：
1. 调试模式开启
2. 没有使用 OPcache
3. 每次请求都重新加载容器

**解决方案**：

```php
// 1. 确保生产环境禁用调试
// .env.production
APP_ENV=production
APP_DEBUG=false

// 2. 启用 OPcache
// php.ini
opcache.enable=1
opcache.memory_consumption=128
opcache.max_accelerated_files=4000

// 3. 缓存容器
class CachedRuntime extends SymfonyRuntime
{
    private ?ContainerInterface $cachedContainer = null;

    private function createContainer(): ContainerInterface
    {
        if (null !== $this->cachedContainer) {
            return $this->cachedContainer;
        }

        $container = $this->buildContainer();

        if (!$this->options['debug']) {
            $this->cachedContainer = $container;
        }

        return $container;
    }
}
```

### 5.5 切换 Runtime 不生效

**问题**：设置了 `APP_RUNTIME` 环境变量，但没有生效。

**原因**：
1. `vendor/autoload_runtime.php` 是旧的
2. 环境变量被硬编码覆盖

**解决方案**：

```bash
# 1. 重新生成 autoload_runtime.php
composer dump-autoload

# 2. 检查生成的文件
grep 'APP_RUNTIME' vendor/autoload_runtime.php

# 3. 测试环境变量
APP_RUNTIME="App\\Runtime\\CustomRuntime" php public/index.php

# 4. 验证 Runtime 类被加载
# 在 Runtime 构造函数中添加日志
public function __construct(array $options = [])
{
    error_log("Runtime loaded: " . get_class($this));
    parent::__construct($options);
}
```

---

## 总结

### 快速参考

**创建自定义 Runtime 的步骤**：

1. ✅ 继承 `SymfonyRuntime` 或 `GenericRuntime`
2. ✅ 实现 `getRunner()` 方法
3. ✅ 可选：重写 `getArgument()` 方法
4. ✅ 配置 `composer.json` 或创建代理类
5. ✅ 运行 `composer dump-autoload`

**推荐的项目结构**：

```
project/
├── public/
│   └── index.php
├── src/
│   └── Runtime/
│       ├── AppRuntime.php           # 主 Runtime
│       └── Psr7Runtime.php           # PSR-7 Runtime
├── runtime/                          # 代理类（可选）
│   └── Psr/
│       └── Http/
│           └── Server/
│               └── RequestHandlerInterfaceRuntime.php
├── composer.json
└── .env
```

**关键要点**：

- 🔧 **Runtime 是应用的启动器**，负责创建依赖和运行应用
- 🎯 **继承而非修改**，通过继承来扩展功能
- 📦 **零配置优先**，尽量使用自动发现机制
- 🚀 **性能优化**，生产环境禁用调试，启用缓存
- 🛡️ **错误处理**，统一的错误处理机制

**进一步学习**：

- 完整文档：[docs/symfony-runtime.md](symfony-runtime.md)
- Symfony 官方文档：https://symfony.com/doc/current/components/runtime.html
- PSR 标准：https://www.php-fig.org/psr/

---

**祝您使用愉快！**
