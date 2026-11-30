# 属性系统

Kuiper 框架全面采用 PHP 8 的属性（Attributes）系统进行声明式配置，替代传统的 DocBlock 注解。属性系统提供了类型安全、IDE 支持和更好的性能。

::: tip 什么是属性？
属性（Attributes）是 PHP 8 引入的原生元数据声明机制，类似于 Java 的注解或 Python 的装饰器。它允许在类、方法、属性等代码结构上添加结构化的元数据，框架可以通过反射读取这些元数据进行相应的处理。
:::

## 什么是 PHP 8 Attribute

### 基本概念

**属性**是 PHP 8 引入的一种元数据声明机制，使用 `#[Attribute]` 语法将结构化数据附加到类、方法、属性、参数等代码元素上。

**反射**是读取属性的工具，PHP 的反射 API 提供了 `getAttributes()` 方法来获取声明在代码元素上的属性。

### 与 DocBlock 注解的区别

| 特性 | DocBlock 注解 | PHP 8 属性 |
|------|---------------|------------|
| **类型安全** | ❌ 字符串，无类型检查 | ✅ 原生 PHP 对象，类型安全 |
| **IDE 支持** | ⚠️ 需要插件支持 | ✅ 原生支持，自动补全和跳转 |
| **性能** | ⚠️ 需要解析字符串 | ✅ 直接访问，更快 |
| **可继承** | ❌ 不支持 | ✅ 支持属性继承 |
| **可重复** | ❌ 手动处理重复 | ✅ 原生支持重复标记 |
| **语法高亮** | ❌ 无语法高亮 | ✅ 完整的语法高亮 |

::: details DocBlock 注解示例（旧方式）
```php
/**
 * @Route("/users", methods={"GET"})
 * @Cache(ttl=3600)
 */
public function index() {}
```
这种方式存在以下问题：
- 字符串拼写错误无法被检测
- IDE 无法提供参数类型提示
- 需要额外的注解解析库
:::

::: details PHP 8 属性示例（新方式）
```php
#[GetMapping("/users")]
#[Cache(ttl: 3600)]
public function index() {}
```
这种方式的优势：
- 类型安全，编译时检查
- IDE 原生支持
- 无需额外解析库
:::

### 为什么使用属性系统

**1. 类型安全**

```php
use kuiper\di\attribute\Component;
#[Component]  // ✅ 编译时检查
class UserService {}

// 错误示例
#[Compnent]  // ❌ 类名拼写错误，立即报错
class UserService {}
```

**2. IDE 支持**

```php
#[GetMapping(
    path: "/users",  // IDE 自动提示参数名
    name: "user_list"  // IDE 显示参数类型
)]
```

**3. 性能优势**

属性在编译时就被解析为 PHP 对象，运行时无需额外的字符串解析，性能更优。

**4. 可读性**

```php
// 属性方式：一目了然
#[Controller]
#[GetMapping("/users")]
class UserController {}

// DocBlock 方式：需要阅读注释
/**
 * @Controller
 * @Route("/users")
 */
class UserController {}
```

## 框架提供的属性类型

Kuiper 框架提供了丰富的属性类型，涵盖了依赖注入、Web 路由、中间件等方面。

### DI 属性

依赖注入相关的属性用于声明组件和配置。

#### #[Service]

标记类为可被容器管理的**业务服务**。业务类推荐用它。

```php
<?php
use kuiper\di\attribute\Service;

#[Service(description: '用户与订单的业务编排')]
class UserService
{
    // ...
}
```

**参数**：
- `value` (string, optional): 组件名称，默认为类的完全限定名
- `description` (string, optional): 人读描述，目前不参与运行时逻辑，
  可供代码生成、文档工具或外部扫描使用

#### #[Component]

标记类为可被容器管理的组件，语义中立。

```php
<?php
use kuiper\di\attribute\Component;

#[Component]
class UserOrderCache
{
    // ...
}
```

**参数**：
- `value` (string, optional): 组件名称，默认为类的完全限定名

`#[Service]` 继承自 `#[Component]`，两者的**依赖注入行为完全等价**
（都由组件扫描器识别、注册为容器 bean、默认 Singleton 作用域），
区别只在语义与多出的 `description` 参数。框架自带组件的注解
（`#[Controller]`、`#[RpcService]`、`#[RpcClient]`、`#[HttpClient]`、
`#[EventListener]`、`#[Configuration]`、`#[Command]`）也都继承自 `#[Component]`。

#### #[Configuration]

标记类为配置类，可以包含 Bean 定义。

```php
<?php

#[Configuration]
class AppConfiguration
{
    // ...
}
```

**参数**：
- `dependsOn` (string[], optional): 依赖的其他配置类

#### #[Bean]

标记配置类中的方法为 Bean 定义方法。

```php
<?php

#[Configuration]
class DatabaseConfiguration
{
    #[Bean]
    public function connection(): Connection
    {
        return new Connection('mysql://localhost');
    }
}
```

**参数**：
- `name` (string, optional): Bean 名称，默认为方法名

### Web 属性

Web 框架相关的属性用于声明路由、控制器和中间件。

#### #[Controller]

标记类为 Web 控制器。

```php
<?php
use kuiper\web\attribute\Controller;

#[Controller]  // 继承自 Component
class UserController
{
    // ...
}
```

#### 路由属性

定义 HTTP 路由，将 URL 映射到控制器方法。

```php
<?php
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\PutMapping;
use kuiper\web\attribute\DeleteMapping;
use kuiper\web\attribute\PatchMapping;
use kuiper\web\attribute\RequestMapping;

#[Controller]
class UserController
{
    #[GetMapping("/users")]
    public function index(): array {}

    #[PostMapping("/users")]
    public function create(): array {}

    #[PutMapping("/users/{id}")]
    public function update(int $id): array {}

    #[DeleteMapping("/users/{id}")]
    public function delete(int $id): void {}

    #[PatchMapping("/users/{id}")]
    public function patch(int $id): array {}

    #[RequestMapping(
        path: "/users/{id}",
        methods: ["GET", "POST"]
    )]
    public function mixed(int $id): array {}
}
```

**参数**：
- `path` (string|array): URL 路径，支持路径参数
- `name` (string, optional): 路由名称
- `methods` (array, only for RequestMapping): HTTP 方法列表

#### 中间件属性

为路由或控制器添加中间件。

```php
<?php
use kuiper\web\attribute\CsrfToken;
use kuiper\web\attribute\LoginOnly;
use kuiper\web\attribute\PreAuthorize;
use kuiper\web\attribute\RateLimit;
use kuiper\web\attribute\ErrorHandler;

#[Controller]
class PaymentController
{
    #[CsrfToken]
    #[PostMapping("/payment")]
    public function payment(): array {}

    #[LoginOnly]
    #[GetMapping("/dashboard")]
    public function dashboard(): array {}

    #[PreAuthorize("has_role('admin')")]
    #[DeleteMapping("/users/{id}")]
    public function delete(int $id): void {}

    #[RateLimit(requests: 100, window: 60)]
    #[GetMapping("/api/data")]
    public function data(): array {}

    #[ErrorHandler(exception: "ValidationException", handler: "handleValidationError")]
    #[PostMapping("/validate")]
    public function validate(): array {}
}
```

## 如何使用属性

### 定义和使用 #[Component]

```php
<?php
declare(strict_types=1);

namespace App\service;

use kuiper\di\attribute\Service;


#[Service]
class EmailService
{
    public function send(string $to, string $subject, string $body): bool
    {
        // 发送邮件逻辑
        return true;
    }
}
```

### 定义和使用 #[Configuration]

```php
<?php
declare(strict_types=1);

namespace App\attributes;

use App\service\EmailService;
use App\service\SmtpEmailService;

#[Configuration]
class EmailConfiguration
{
    #[Bean]
    public function emailService(): EmailService
    {
        return new SmtpEmailService(
            host: 'smtp.example.com',
            port: 587,
            username: 'user@example.com',
            password: 'secret'
        );
    }
}
```

### 定义和使用 Web 路由属性

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\PutMapping;
use kuiper\web\attribute\DeleteMapping;
use App\service\UserService;

#[Controller]
class UserController
{
    public function __construct(
        private UserService $userService
    ) {}

    #[GetMapping("/users")]
    public function index(): array
    {
        return $this->userService->getAll();
    }

    #[GetMapping("/users/{id}")]
    public function show(int $id): array
    {
        return $this->userService->find($id);
    }

    #[PostMapping("/users")]
    public function store(): array
    {
        return $this->userService->create(request()->all());
    }

    #[PutMapping("/users/{id}")]
    public function update(int $id): array
    {
        return $this->userService->update($id, request()->all());
    }

    #[DeleteMapping("/users/{id}")]
    public function destroy(int $id): void
    {
        $this->userService->delete($id);
    }
}
```

### 组合使用多个属性

```php
<?php
#[Controller]
#[RateLimit(requests: 100, window: 60)]
class ApiController
{
    #[LoginOnly]
    #[CsrfToken(except: ["api"])]
    #[GetMapping("/api/users")]
    public function users(): array
    {
        // ...
    }

    #[PreAuthorize("has_role('admin')")]
    #[RateLimit(requests: 10, window: 60)]
    #[PostMapping("/api/admin/users")]
    public function createUser(): array
    {
        // ...
    }
}
```

## 自定义属性

### 定义自定义属性

```php
<?php
declare(strict_types=1);

namespace App\attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
class Cache
{
    public function __construct(
        public readonly int $ttl = 3600,
        public readonly string $key = ''
    ) {}
}
```

**属性目标**：
- `Attribute::TARGET_CLASS`: 可用于类
- `Attribute::TARGET_METHOD`: 可用于方法
- `Attribute::TARGET_PROPERTY`: 可用于属性
- `Attribute::TARGET_PARAMETER`: 可用于参数
- `Attribute::TARGET_ALL`: 可用于任何目标

**可重复标记**：

```php
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
class Log
{
    public function __construct(
        public readonly string $level,
        public readonly string $message
    ) {}
}
```

### 使用自定义属性

```php
<?php
use App\attribute\Cache;

#[Controller]
class ProductController
{
    #[Cache(ttl: 600, key: "products")]
    #[GetMapping("/products")]
    public function index(): array
    {
        // ...
    }
}
```

## 属性与反射的关系

### 读取属性

框架通过反射 API 读取属性：

```php
<?php
$reflectionClass = new ReflectionClass(UserController::class);

// 获取所有属性
$attributes = $reflectionClass->getAttributes();

// 获取特定类型的属性
$controllerAttrs = $reflectionClass->getAttributes(Controller::class);

// 获取实例化属性对象
foreach ($controllerAttrs as $attr) {
    $controller = $attr->newInstance();
    // 使用 $controller
}
```

### 读取方法属性

```php
<?php
$reflectionMethod = $reflectionClass->getMethod('index');

// 获取方法的 GetMapping 属性
$mappingAttrs = $reflectionMethod->getAttributes(GetMapping::class);

foreach ($mappingAttrs as $attr) {
    $mapping = $attr->newInstance();
    echo $mapping->path;  // 输出路由路径
}
```

## 高级内容

### 属性继承

属性可以被子类继承。

```php
<?php
#[Cache(ttl: 3600)]
class BaseController
{
    // ...
}

#[Controller]
class UserController extends BaseController
{
    // UserController 继承了 BaseController 的 Cache 属性
}
```

::: tip 继承行为
默认情况下，属性会被继承。如果不希望属性被继承，可以在定义时使用 `Attribute::TARGET_CLASS` 而不设置继承标志。
:::

### 属性重复

某些属性可以多次使用。

```php
<?php
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
class Log
{
    public function __construct(
        public readonly string $level,
        public readonly string $message
    ) {}
}

#[Log(level: "info", message: "Request received")]
#[Log(level: "debug", message: "Request details")]
public function index(): array
{
    // ...
}
```

### 属性参数

属性可以接受各种类型的参数。

```php
<?php
#[Cache(
    ttl: 600,          // 整数
    key: "products",   // 字符串
    tags: ["api", "v1"], // 数组
    enabled: true      // 布尔值
)]
public function index(): array {}
```

## 完整示例

下面是一个完整的示例，展示各种属性的实际应用。

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\LoginOnly;
use kuiper\web\attribute\RateLimit;
use App\attribute\Cache;
use App\service\UserService;

#[Controller]
#[RateLimit(requests: 100, window: 60)]
class UserController
{
    public function __construct(
        private UserService $userService
    ) {}

    #[Cache(ttl: 300, key: "users")]
    #[GetMapping("/users")]
    public function index(): array
    {
        return $this->userService->getAll();
    }

    #[LoginOnly]
    #[PostMapping("/users")]
    public function store(): array
    {
        return $this->userService->create(request()->all());
    }

    #[Cache(ttl: 600, key: "user_{id}")]
    #[GetMapping("/users/{id}")]
    public function show(int $id): array
    {
        return $this->userService->find($id);
    }
}
```

## 下一步

了解了属性系统后，您可以：

- 🔄 [应用生命周期](/concepts/application-lifecycle.md) - 了解属性如何被框架处理
- ⚙️ [配置系统](/concepts/configuration.md) - 掌握容器配置的高级用法
- 📚 [API 参考](/api/) - 查看所有可用属性的详细文档
