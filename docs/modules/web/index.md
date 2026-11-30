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
- ✅ **类型安全**: 利用 PHP 8.1+ 类型系统，提供编译时检查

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
    public function show(int $id): array
    {
        return $this->userService->find($id);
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
return [
    'application' => [
        'name' => env('APP_NAME', 'my-app'),
        'debug' => env('APP_DEBUG', true),
    ],
    'web' => [
        'router_cache_path' => env('ROUTER_CACHE_PATH', __DIR__ . '/../runtime/router'),
    ],
];
```

## 架构概览

Web 模块遵循标准的 MVC 模式，但更灵活：

```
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
#[GetMapping("/path")]       // GET 请求
#[PostMapping("/path")]      // POST 请求
#[PutMapping("/path")]       // PUT 请求
#[DeleteMapping("/path")]    // DELETE 请求
#[PatchMapping("/path")]     // PATCH 请求
#[OptionsMapping("/path")]   // OPTIONS 请求

#[RequestMapping(path: "/path", methods: ["GET", "POST"])]  // 多方法
```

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

```php
'web' => [
    // 路由缓存路径（生产环境建议启用）
    'router_cache_path' => __DIR__ . '/../runtime/router',

    // 中间件配置
    'middleware' => [
        // 全局中间件
        'global' => [
            AccessLogMiddleware::class,
        ],
    ],
],
```

### 环境变量

```bash
# 应用环境
APP_ENV=production

# 调试模式
APP_DEBUG=false

# 路由缓存路径
ROUTER_CACHE_PATH=/path/to/cache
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
