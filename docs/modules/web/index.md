# Web 模块

Kuiper Web 模块是一个基于 Slim 4 的现代化 Web 框架，提供 PSR-7 兼容的 HTTP 请求处理、灵活的路由系统、强大的中间件支持和多种视图引擎集成。

## 特性

- ✅ **PSR-7 兼容**: 完全遵循 PSR-7 HTTP 消息接口标准
- ✅ **属性路由**: 使用 PHP 8 Attribute 定义路由，简洁直观
- ✅ **依赖注入**: 与 Kuiper DI 容器深度集成，支持自动注入
- ✅ **中间件系统**: 灵活的中间件机制，支持全局和路由级别中间件
- ✅ **视图支持**: 内置 PHP 和 Twig 模板引擎支持
- ✅ **错误处理**: 统一的异常处理和错误响应机制
- ✅ **RESTful 支持**: 完整支持 RESTful API 设计模式
- ✅ **类型声明**: 利用 PHP 8.x 类型系统约束参数与返回值（路由参数恒为字符串，见[路由定义](routing.md)）

## 快速开始

### 基本使用

创建一个简单的控制器：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]  // 标记为 Web 控制器（已继承 Component）
class HomeController
{
    #[GetMapping("/")]  // 定义路由：GET /
    public function index(): string
    {
        return "Hello, Kuiper!";
    }

    #[GetMapping("/hello/{name}")]  // 带路径参数的路由
    public function greet(string $name): string
    {
        return sprintf("Hello, %s!", $name);
    }
}
```

访问 `http://localhost:8000/` 将显示 "Hello, Kuiper!"。

### 使用依赖注入

在控制器中注入服务：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\service\UserService;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]
class UserController
{
    public function __construct(
        private UserService $userService  // 依赖自动注入
    ) {}

    #[GetMapping("/users/{id}")]
    public function show(string $id): array
    {
        // 路由参数恒为字符串，需要时自行强转
        return $this->userService->find((int) $id);
    }
}
```

### 注册控制器

在 `src/container.php` 中配置组件扫描：

```php
<?php
return [
    // 扫描控制器所在的命名空间
    'component_scan' => [
        'App\\controller',
        'App\\attributes',
    ],
    // Web 框架配置
    'configuration' => [
        \kuiper\web\WebConfiguration::class,
    ],
];
```

### 配置应用

在 `src/config.php` 中添加 Web 配置：

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        'name' => env('APP_NAME', 'my-app'),
        'debug' => env('APP_DEBUG', true),
        'web' => [
            // 访问日志（默认开启，自动注入 kuiper\web\middleware\AccessLog）
            'access_log_enabled' => env('WEB_ACCESS_LOG_ENABLED', true),
            // RPC HTTP 请求（POST /rpc）也计入访问日志（默认开启）
            'access_log_include_rpc' => env('WEB_ACCESS_LOG_INCLUDE_RPC', true),
            // 视图引擎（默认 twig，需安装 twig/twig 才生效）
            'view' => [
                'engine' => env('WEB_VIEW_ENGINE', 'twig'),
                'path' => env('WEB_VIEW_PATH', __DIR__ . '/../resources/views'),
            ],
        ],
    ],
];
```

::: warning 注意
全局函数 `env()` 需要先导入：`use function kuiper\helper\env;`。
Web 模块的配置键全部位于 `application.web.*` 下，不存在顶层 `web` 配置，
也没有 `router_cache_path` 配置（路由缓存尚未实现）。
:::

## 架构概览

Web 模块遵循标准的 MVC 模式，但更灵活：

```text
请求 → 中间件链 → 路由匹配 → 控制器 → 响应
                 ↓
            属性处理器
```

### 请求处理流程

1. **接收请求**: Web 服务器接收 HTTP 请求
2. **全局中间件**: 执行全局中间件（如日志、CORS）
3. **路由匹配**: 根据请求方法和路径匹配路由
4. **路由中间件**: 执行路由级别的中间件（如 CSRF、认证）
5. **控制器执行**: 调用控制器方法处理业务逻辑
6. **响应生成**: 返回响应，经过中间件处理后发送给客户端

### PSR-7 消息接口

Web 模块完全遵循 PSR-7 标准，使用接口：
- `Psr\Http\Message\ServerRequestInterface`: 服务器请求
- `Psr\Http\Message\ResponseInterface`: HTTP 响应

## 支持的 HTTP 方法

Web 模块支持所有标准 HTTP 方法：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\DeleteMapping;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\OptionsMapping;
use kuiper\web\attribute\PatchMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\PutMapping;
use kuiper\web\attribute\RequestMapping;

#[Controller]
class HttpMethodController
{
    #[GetMapping('/path')]       // GET 请求
    public function get(): string { return 'GET'; }

    #[PostMapping('/path')]      // POST 请求
    public function post(): string { return 'POST'; }

    #[PutMapping('/path')]       // PUT 请求
    public function put(): string { return 'PUT'; }

    #[PatchMapping('/path')]     // PATCH 请求
    public function patch(): string { return 'PATCH'; }

    #[DeleteMapping('/path')]    // DELETE 请求
    public function delete(): string { return 'DELETE'; }

    #[OptionsMapping('/path')]   // OPTIONS 请求
    public function options(): string { return 'OPTIONS'; }

    // 同一路径响应多个方法：路径是第一个参数，HTTP 方法用 method（单数）
    #[RequestMapping('/multi', method: ['GET', 'POST'])]
    public function multi(): string { return 'GET or POST'; }
}
```

::: warning 注意
`RequestMapping` 的构造参数是 `mapping`（路径）、`name`（路由名）、
`method`（HTTP 方法，**单数**）——没有 `path:` / `methods:` 命名参数。
:::

## 文档导航

- [路由定义](routing.md) - 路由属性和路径参数
- [控制器](controller.md) - 控制器创建和最佳实践
- [中间件](middleware.md) - 内置中间件和自定义中间件
- [请求响应](request-response.md) - 处理请求和生成响应
- [视图集成](views.md) - PHP 和 Twig 模板引擎
- [错误处理](error-handling.md) - 异常处理和错误响应
- [测试](testing.md) - Web 应用测试指南

## 配置选项

### 应用配置

Web 模块的配置键全部位于 `application.web.*` 下：

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        'web' => [
            // 访问日志：开启后自动注入 kuiper\web\middleware\AccessLog（默认开启）
            'access_log_enabled' => env('WEB_ACCESS_LOG_ENABLED', true),
            // RPC HTTP 请求（POST /rpc）也计入访问日志（默认开启；
            // 关闭后 access.log 只记 web 请求，RPC 流量需另配
            // kuiper\rpc\server\middleware\AccessLog 才可见）
            'access_log_include_rpc' => env('WEB_ACCESS_LOG_INCLUDE_RPC', true),

            // 全局中间件：扁平数组，键为优先级（数值小的先执行）或字符串 id
            'middleware' => [
                100 => \App\middleware\CorsMiddleware::class,
            ],

            // 视图引擎（默认 twig，需安装 twig/twig 才生效）
            'view' => [
                'engine' => env('WEB_VIEW_ENGINE', 'twig'),
                'path' => env('WEB_VIEW_PATH', __DIR__ . '/../resources/views'),
            ],

            // 错误处理
            'error' => [
                'include_stacktrace' => env('WEB_ERROR_INCLUDE_STACKTRACE', 'on_trace_param'),
                'handlers' => [
                    // 异常类 => 错误处理器类
                ],
            ],

            // 可信反向代理：IP 或 CIDR 网段（也可用环境变量 WEB_TRUSTED_PROXIES，
            // 逗号分隔）。反向代理部署必须配置，否则限流键与访问日志拿到的都是
            // 代理 IP，全站会共享同一个限流桶
            'trusted_proxies' => ['10.0.0.0/8', '192.168.1.100'],
            // 可信代理跳数（含 REMOTE_ADDR 本身，默认 1）：1 表示只信任直连代理，
            // 客户端 IP 取 X-Forwarded-For 最右一条；链路上多一层可信代理时设为 2。
            // 可信网段较宽时（如 10.0.0.0/8 同时覆盖 ingress 与 Pod 网段）必须保持
            // 默认，否则真实客户端地址会被当作代理剥离，采信伪造的 XFF 条目
            'trusted_proxy_hops' => 1,
        ],
    ],
];
```

::: warning 路由缓存尚未实现
不存在 `router_cache_path` 配置键和 `ROUTER_CACHE_PATH` 环境变量。
路由在每次容器启动时由 `AttributeProcessor` 扫描注册。
:::

### 环境变量

```bash
# 应用环境
APP_ENV=production

# 调试模式
APP_DEBUG=false

# 访问日志（默认开启）
WEB_ACCESS_LOG_ENABLED=true

# 视图引擎与模板目录
WEB_VIEW_ENGINE=twig
WEB_VIEW_PATH=/path/to/views

# 会话
WEB_SESSION_ENABLED=true

# 健康检查端点（默认关闭）
WEB_HEALTH_CHECK_ENABLED=false

# 可信反向代理（IP 或 CIDR 网段，逗号分隔）
WEB_TRUSTED_PROXIES=192.168.1.100,10.0.0.0/8

# 可信代理跳数（含 REMOTE_ADDR 本身，默认 1）
WEB_TRUSTED_PROXY_HOPS=1
```

## 下一步

- 学习[路由定义](routing.md)以创建灵活的 URL 结构
- 了解[控制器](controller.md)以组织业务逻辑
- 探索[中间件](middleware.md)以添加横切关注点
- 查看[请求响应](request-response.md)以处理 HTTP 消息

## 更多资源

- [PSR-7: HTTP Message Interface](https://www.php-fig.org/psr/psr-7/)
- [PSR-11: Container Interface](https://www.php-fig.org/psr/psr-11/)
- [Slim Framework 文档](https://www.slimframework.com/docs/)
- [Kuiper 框架文档](https://kuiper-framework.github.io/)
