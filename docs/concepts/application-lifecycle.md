# 应用生命周期

理解 Kuiper 应用的生命周期对于开发高效、可维护的应用至关重要。本文档详细说明应用从启动到处理请求的完整流程。

::: tip 生命周期概述
Kuiper 应用的生命周期分为两个主要阶段：
1. **启动阶段**：容器初始化、组件扫描、配置加载
2. **请求处理阶段**：接收请求、路由匹配、中间件执行、控制器调用
:::

## 应用启动流程

应用启动是指从入口文件加载 `vendor/autoload_runtime.php` 到容器完全构建完成的过程。
v0.9 起入口不再显式创建应用——Symfony Runtime 体系会自动完成容器构建。

### 启动流程图

```mermaid
graph TD
    A[public/index.php] --> B[加载 vendor/autoload_runtime.php]
    B --> C[Runtime 启动]
    C --> D[加载配置文件]
    D --> E[创建容器构建器]
    E --> F[扫描组件]
    F --> G[处理配置类]
    G --> H[注册 Bean]
    H --> I[构建容器]
    I --> J[应用就绪]

    style A fill:#e1f5ff
    style J fill:#c8e6c9
```

### 详细启动步骤

#### 1. 入口文件加载

```php
<?php
// public/index.php
use Psr\Http\Server\RequestHandlerInterface;

require_once dirname(__DIR__, 1).'/vendor/autoload_runtime.php';

return function (\Psr\Container\ContainerInterface $container) {
    return $container->get(RequestHandlerInterface::class);
};
```

**作用**：
- 加载 Symfony Runtime 的自动加载入口
- 由 `kuiper\runtime\Runtime` 接管后续的容器构建
- 从容器中取出 `RequestHandlerInterface` 交给 Runtime 驱动

::: warning 根目录必须有 `.env`
`symfony/runtime` 的 `bootEnv()` 会读取 `project_dir/.env`，文件缺失直接抛
`PathException` 导致 500（只有 `.env.local` 不够）。新项目请至少提交一份
只含非敏感默认值的 `.env`（或部署流程里 `cp .env.example .env`）。
:::

#### 2. 配置文件加载

**config.php 加载**：

```php
<?php
// src/config.php
return [
    'application' => [
        'name' => env('APP_NAME', 'my-app'),
        'debug' => env('APP_DEBUG', false),
    ],
    'logging' => [
        'path' => env('LOGGING_PATH', 'logs'),
    ],
];
```

**container.php 加载**：

```php
<?php
// src/container.php
return [
    'component_scan' => [
        'App\\controller',
        'App\\service',
        'App\\attributes',
    ],
    'configuration' => [
        AppConfiguration::class,
    ],
];
```

::: tip 配置文件路径的来源
`config.php` 与 `container.php` 的路径不再由入口代码传入，而是由
`kuiper\runtime\Runtime` 解析，优先级为：

1. `composer.json` 的 `extra.kuiper.config-file`（指向容器配置文件）
2. 环境变量 `APP_CONFIG_FILE`（应用配置）、`APP_CONTAINER_CONFIG`（容器配置）
3. 缺省值 `{basePath}/src/config.php` 与 `{basePath}/src/container.php`
:::

::: tip 配置类的自动装配
框架与各库包的配置类由自动装配清单接管（kuiper 与库包在 composer.json 的
`extra.kuiper.configuration` 里声明，运行时从 installed.json 聚合），
`configuration` 里只需列出应用自己的配置类；确需覆盖框架默认时才在这里
显式列出被覆盖的配置类。详见 [配置系统](/concepts/configuration#配置类的自动装配)。
:::

::: tip 配置加载顺序
1. 加载 `config.php`：应用级配置
2. 加载 `container.php`：容器配置
3. 替换环境变量：处理 `env()` 调用
4. 合并默认配置：框架提供的默认值
:::

#### 3. 容器构建过程

```mermaid
graph LR
    A[ContainerBuilder] --> B[添加定义源]
    B --> C[启用属性扫描]
    C --> D[启用自动装配]
    D --> E[构建容器]

    style A fill:#fff3e0
    style E fill:#e8f5e9
```

**关键步骤**：

1. **创建定义源**：从配置文件和属性创建定义源
2. **启用属性扫描**：启用 PHP 8 属性支持
3. **启用自动装配**：自动分析构造函数参数
4. **组件扫描**：扫描指定命名空间下的 `#[Component]` 类
5. **配置类处理**：处理 `#[Configuration]` 类和 `#[Bean]` 方法
6. **构建容器**：创建最终的容器实例

#### 4. 组件扫描

```php
<?php
// 容器扫描指定命名空间
$namespaces = [
    'App\\controller',
    'App\\service',
    'App\\repository',
];

foreach ($namespaces as $namespace) {
    // 扫描类文件
    $classes = $this->scanNamespace($namespace);

    foreach ($classes as $class) {
        // 检查是否有 #[Component] 属性
        if ($this->hasComponentAttribute($class)) {
            // 注册到容器
            $container->set($class, \DI\autowire($class));
        }
    }
}
```

::: details 组件扫描细节
组件扫描通过以下方式工作：
1. 使用 Composer 的 ClassLoader 定位类文件
2. 反射读取类的属性
3. 检查是否有 `#[Component]` 或其子属性
4. 将符合条件的类注册到容器
5. 解析类的构造函数依赖
:::

#### 5. 配置类处理

```php
<?php
#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function databaseConnection(): Connection
    {
        return new Connection(
            host: 'localhost',
            port: 3306
        );
    }

    #[Bean]
    public function userRepository(Connection $connection): UserRepository
    {
        return new DatabaseUserRepository($connection);
    }
}
```

**处理流程**：

```mermaid
graph TD
    A[发现 #[Configuration] 类] --> B[实例化配置类]
    B --> C[扫描 #[Bean] 方法]
    C --> D[分析方法参数依赖]
    D --> E[从容器获取依赖]
    E --> F[调用方法创建 Bean]
    F --> G[注册 Bean 到容器]

    style A fill:#e3f2fd
    style G fill:#c8e6c9
```

#### 6. Bean 注册

Bean 是配置类中通过 `#[Bean]` 方法定义的组件。

```php
<?php
#[Bean('userService')]  // 自定义名称
public function userService(): UserService
{
    return new UserService();
}
```

**Bean 特点**：
- 可以自定义名称
- 可以访问容器中的其他组件
- 可以包含复杂的初始化逻辑
- 按需创建（懒加载）

::: tip Bean vs Component
- **Component**：简单组件，通过构造函数注入依赖
- **Bean**：复杂组件，通过方法参数注入依赖，可以包含初始化逻辑
:::

## 请求处理流程

请求处理是指从接收 HTTP 请求到返回响应的完整过程。

### 请求处理流程图

```mermaid
graph TD
    A[HTTP 请求] --> B[public/index.php]
    B --> C[获取 RequestHandlerInterface]
    C --> D[请求进入 Slim 框架]
    D --> E[中间件链前置处理]
    E --> F[路由匹配]
    F --> G[控制器实例化]
    G --> H[调用控制器方法]
    H --> I[返回响应]
    I --> J[中间件链后置处理]
    J --> K[返回 HTTP 响应]

    style A fill:#e3f2fd
    style K fill:#c8e6c9
```

### 详细请求处理步骤

#### 1. 请求接收（public/index.php）

```php
<?php
// public/index.php
use Psr\Http\Server\RequestHandlerInterface;

// 加载 Composer 自动加载
require_once dirname(__DIR__, 1).'/vendor/autoload_runtime.php';

// 从容器中获取请求处理器
return function (\Psr\Container\ContainerInterface $container) {
    return $container->get(RequestHandlerInterface::class);
};
```

::: details 入口文件的作用
- 加载 Symfony Runtime 的自动加载入口
- 容器由 `kuiper\runtime\Runtime` 构建，入口无需关心配置文件路径
- 返回请求处理器
- 每个请求都会经过这个文件
:::

#### 2. 路由匹配

Slim 框架接收请求后，会进行路由匹配：

```php
<?php
#[Controller]
class UserController
{
    #[GetMapping("/users/{id}")]
    public function show(int $id): array
    {
        // {id} 会被自动解析并注入到 $id 参数
    }
}
```

**路由匹配过程**：

```mermaid
graph LR
    A[请求路径] --> B[遍历路由表]
    B --> C[匹配 HTTP 方法]
    C --> D[匹配 URL 模式]
    D --> E[提取路径参数]
    E --> F[找到目标控制器方法]

    style A fill:#e3f2fd
    style F fill:#c8e6c9
```

::: tip 路由缓存
v0.9 未启用路由缓存：路由表在每次请求时由属性处理器重新扫描并注册
（`WebConfiguration` 用 `AppFactory::createFromContainer()` 创建 Slim 应用，
容器中注册的是 `Slim\App` 本身，未提供自定义的 `RouteCollector`）。
:::

#### 3. 中间件链执行

中间件在控制器方法前后执行，提供请求预处理和响应后处理。

```mermaid
sequenceDiagram
    participant Req as 请求
    participant M1 as 中间件 1
    participant M2 as 中间件 2
    participant Ctrl as 控制器
    participant M2 as 中间件 2 (后)
    participant M1 as 中间件 1 (后)
    participant Res as 响应

    Req->>M1: 进入
    M1->>M2: 进入
    M2->>Ctrl: 调用
    Ctrl->>M2: 返回
    M2->>M1: 返回
    M1->>Res: 返回
```

**常见中间件**：

- **ErrorMiddleware**：错误处理
- **BodyParsingMiddleware**：请求体解析
- **RoutingMiddleware**：路由匹配
- **SessionMiddleware**：会话管理
- **CsrfTokenMiddleware**：CSRF 保护

::: tip 中间件顺序
中间件的执行顺序很重要。通常顺序为：
1. 错误处理
2. 请求体解析
3. 路由匹配
4. 应用中间件
5. 控制器执行
:::

#### 4. 控制器调用

```php
<?php
#[Controller]
class UserController
{
    public function __construct(
        private UserService $userService  // 依赖注入
    ) {}

    #[GetMapping("/users/{id}")]
    public function show(int $id, ServerRequestInterface $request): ResponseInterface
    {
        // 1. 参数已自动注入
        // 2. 依赖已自动注入
        // 3. 执行业务逻辑
        $user = $this->userService->find($id);

        // 4. 返回响应
        return new JsonResponse($user);
    }
}
```

**控制器执行流程**：

```mermaid
graph TD
    A[路由匹配成功] --> B[从容器获取控制器]
    B --> C[注入构造函数依赖]
    C --> D[解析方法参数]
    D --> E[注入路径参数]
    E --> F[调用控制器方法]
    F --> G[处理业务逻辑]
    G --> H[返回响应对象]

    style A fill:#e3f2fd
    style H fill:#c8e6c9
```

::: tip 控制器最佳实践
- 保持控制器精简：只处理 HTTP 相关逻辑
- 业务逻辑放在服务层
- 使用依赖注入获取服务
- 返回 PSR-7 响应对象
:::

#### 5. 响应返回

```php
<?php
// 控制器返回响应
return new JsonResponse([
    'id' => $user->id,
    'name' => $user->name,
]);
```

**响应处理流程**：

```mermaid
graph LR
    A[控制器返回响应] --> B[中间件后处理]
    B --> C[格式化响应]
    C --> D[添加响应头]
    D --> E[发送响应体]
    E --> F[返回给客户端]

    style A fill:#e3f2fd
    style F fill:#c8e6c9
```

## 关键节点说明

### 启动阶段关键节点

| 节点 | 作用 | 输入 | 输出 |
|------|------|------|------|
| **配置加载** | 加载应用配置 | 配置文件路径 | 配置数组 |
| **容器构建** | 创建 DI 容器 | 配置信息 | 容器实例 |
| **组件扫描** | 发现组件 | 命名空间 | 组件列表 |
| **Bean 注册** | 注册复杂组件 | 配置类 | Bean 实例 |

### 请求处理关键节点

| 节点 | 作用 | 输入 | 输出 |
|------|------|------|------|
| **路由匹配** | 匹配 URL 到控制器 | HTTP 请求 | 路由信息 |
| **中间件前置** | 预处理请求 | HTTP 请求 | 处理后的请求 |
| **控制器调用** | 执行业务逻辑 | 路由参数 | 响应对象 |
| **中间件后置** | 后处理响应 | 响应对象 | 最终响应 |

## 扩展点

Kuiper 应用生命周期提供了多个扩展点，允许开发者插入自定义逻辑。

### 启动阶段扩展

**1. 自定义配置类**

```php
<?php
#[Configuration]
class CustomConfiguration
{
    #[Bean]
    public function customService(): CustomService
    {
        // 自定义初始化逻辑
    }
}
```

**2. 自定义中间件**

```php
<?php
#[Configuration]
class MiddlewareConfiguration
{
    #[Bean]
    public function customMiddleware(): MiddlewareInterface
    {
        return new CustomMiddleware();
    }
}
```

### 请求处理扩展

**1. 全局中间件**

```php
<?php
// 在配置中注册全局中间件
$app->add(new CustomMiddleware());
```

**2. 路由中间件**

```php
<?php
#[CustomMiddleware]
#[GetMapping("/protected")]
public function protectedRoute(): array
{
    // ...
}
```

**3. 事件监听器**

```php
<?php
use kuiper\di\attribute\Component;
#[Component]
class RequestListener
{
    #[EventListener('kernel.request')]
    public function onRequest(RequestEvent $event): void
    {
        // 在请求处理前执行
    }
}
```

## 完整示例

下面是一个完整的生命周期示例，展示从启动到请求处理的全过程。

```php
<?php
// public/index.php
use Psr\Http\Server\RequestHandlerInterface;

require_once dirname(__DIR__, 1).'/vendor/autoload_runtime.php';

return function (\Psr\Container\ContainerInterface $container) {
    return $container->get(RequestHandlerInterface::class);
};
```

```php
<?php
// demo/src/container.php
return [
    'component_scan' => [
        'kuiper\\demo',
    ],
    'configuration' => [
        \kuiper\web\WebConfiguration::class,
    ],
];
```

```php
<?php
// demo/src/config.php
return [
    'application' => [
        'name' => env('APP_NAME', 'demo'),
        'debug' => env('APP_DEBUG', false),
    ],
];
```

```php
<?php
// demo/src/IndexController.php
namespace kuiper\demo;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use Psr\Http\Message\ResponseInterface;
use Laminas\Diactoros\Response\JsonResponse;

#[Controller]
class IndexController
{
    #[GetMapping("/")]
    public function index(): ResponseInterface
    {
        return new JsonResponse(['message' => 'Hello, World!']);
    }
}
```

## 下一步

了解了应用生命周期后，您可以：

- ⚙️ [配置系统](/concepts/configuration.md) - 深入了解配置管理
- 🏷️ [属性系统](/concepts/attributes.md) - 学习如何使用属性扩展功能
- 📚 [Web 框架文档](/modules/web/) - 掌握 Web 开发技巧
