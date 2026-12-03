# 快速开始

欢迎使用 Kuiper 框架！本指南将帮助您在 10 分钟内创建并运行第一个 Kuiper 应用。

::: tip 学习目标
完成本指南后，您将能够：
- 创建一个 Kuiper 应用项目
- 理解项目的核心文件和结构
- 运行您的第一个 Hello World 应用
- 了解基本的路由和控制器概念
:::

## 前置准备

在开始之前，请确保您已经：

- [x] 安装了 PHP 8.2 或更高版本
- [x] 安装了 Composer 2.x
- （可选）已完成 [安装指南](/guide/installation.md)

::: tip 检查环境
运行以下命令检查您的环境：
```bash
php -v      # 应显示 PHP 8.2+
composer -V # 应显示 Composer 2.x
```
:::

## 创建项目

### 步骤 1: 初始化项目

Kuiper 目前没有官方项目骨架包，手动初始化只需四步：

```bash
# 创建项目目录
mkdir my-app && cd my-app

# 创建 composer.json（见下方内容）
cat > composer.json <<'EOF'
{
    "require": {
        "php": "^8.2",
        "kuiper/runtime": "^0.9",
        "kuiper/web": "^0.9"
    },
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    },
    "extra": {
        "runtime": {
            "class": "kuiper\\runtime\\Runtime"
        }
    }
}
EOF

# 安装依赖（自动生成 vendor/autoload_runtime.php 运行时入口）
composer install

# 建立目录结构
mkdir -p public src/controller src/service src/attributes logs
```

::: details 关于 extra.runtime
`extra.runtime.class` 声明 Kuiper 的运行时入口类（`kuiper\runtime\Runtime`），
Composer 安装后会据此生成 `vendor/autoload_runtime.php`——它是所有启动方式的统一入口。
:::

::: tip 为什么不需要单独装 PSR-7 实现
`kuiper/web` 已自带 PSR-17 实现 `nyholm/psr7`（默认）；想换实现可装
`slim/psr7` 或 `laminas/laminas-diactoros` 并设 `WEB_HTTP_FACTORY=slim|laminas-diactoros`。
完整应用必须包含 `kuiper/runtime`——它负责生成 `vendor/autoload_runtime.php`，
只装 `kuiper/web` 会缺该入口、无法启动。
:::

### 步骤 2: 查看项目结构

您的项目结构如下：

```
my-app/
├── public/                     # 公开目录
│   └── index.php             # 前端控制器（下一步创建）
├── src/                        # 应用源代码
│   ├── config.php             # 应用配置文件（下一步创建）
│   ├── container.php          # 容器配置文件（下一步创建）
│   ├── controller/            # 控制器目录
│   ├── service/               # 服务类目录
│   └── attributes/            # 配置类目录
├── logs/                       # 日志目录
├── vendor/                     # Composer 依赖
├── .env                        # 环境变量（稍后创建）
└── composer.json               # Composer 配置
```

## 创建 Hello World 应用

### 步骤 3: 创建控制器

创建 `src/controller/HelloController.php` 文件：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]              // 标记为 Web 控制器（已继承 Component）
class HelloController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping("/")]     // 定义路由：GET /
    public function index(): ResponseInterface
    {
        // 控制器必须返回 ResponseInterface（或 null），由 ControllerTrait 构造响应
        return $this->json(['message' => 'Hello, World!']);
    }

    #[GetMapping("/hello/{name}")]  // 带参数的路由
    public function greet(string $name): ResponseInterface
    {
        // 路径参数按位置注入，类型为 string
        return $this->json(['message' => sprintf('Hello, %s!', $name)]);
    }
}
```

::: details 代码解释
- `declare(strict_types=1)`：启用严格类型模式
- `#[Controller]`：标记此类为 Web 控制器（已继承 Component）
- `extends AbstractController` + `use ControllerTrait`：获得 `json()`/`render()`/`getRequest()` 等能力
- `#[GetMapping("/")]`：定义路由，响应 GET 请求
- 路径参数 `{name}` 按位置注入到方法参数中，值恒为**字符串**（框架不做类型转换）
- 动作方法返回值只能是 `null` 或 `ResponseInterface`，返回 `string`/`array` 会抛
  `BadMethodCallException`
:::

### 步骤 4: 创建容器配置

创建 `src/container.php` 文件，声明组件扫描范围：

```php
<?php
declare(strict_types=1);

return [
    // 扫描 App 命名空间，自动发现 #[Controller] / #[Component] / #[Service] 的类
    'component_scan' => [
        'App\\',
    ],
    // 应用自己的配置类；框架组件（Web / RPC / 缓存等）由自动装配清单接管，
    // 无需在这里列出
    'configuration' => [
        \App\attributes\AppConfiguration::class,
    ],
];
```

::: tip 组件扫描
`component_scan` 会自动扫描指定命名空间下带 `#[Component]` 系列属性的类并注册到容器中，
不需要手动注册每个组件。
:::

### 步骤 5: 创建入口与配置

创建前端控制器 `public/index.php`：

```php
<?php
declare(strict_types=1);

use kuiper\runtime\MappedRequestHandler;
use Psr\Container\ContainerInterface;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return function (ContainerInterface $container): MappedRequestHandler {
    return $container->get(MappedRequestHandler::class);
};
```

创建应用配置 `src/config.php`（本教程只需日志配置）：

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        // 日志配置（注意：配置必须放在 application 键下）
        'logging' => [
            'path' => env('LOGGING_PATH', __DIR__.'/../logs'),
            'loggers' => [
                'root' => [
                    'level' => env('LOGGING_LEVEL', 'info'),
                ],
            ],
        ],
    ],
];
```

### 步骤 6: 启动开发服务器

```bash
# 使用 PHP 内置服务器（注意最后一个参数是运行时入口）
php -S localhost:8000 -t public vendor/autoload_runtime.php
```

::: details 服务器选项
- **PHP 内置服务器**：适合开发环境，无需额外安装
- **Swoole 服务器**：适合生产环境，性能更高（需要安装 Swoole 扩展，见下文）
:::

### 步骤 7: 访问应用

打开浏览器或使用 curl 访问：

```bash
# 访问首页
curl http://localhost:8000/
# 输出: {"message":"Hello, World!"}

# 访问带参数的路由
curl http://localhost:8000/hello/Kuiper
# 输出: {"message":"Hello, Kuiper!"}
```

::: tip 验证成功
如果看到 "Hello, World!" 输出，说明您的 Kuiper 应用已成功运行！
:::

## 常用配置示例

### 环境变量配置

创建 `.env` 文件（从 `.env.example` 复制）：

```bash
# .env
APP_ENV=dev
APP_NAME=my-app

# 日志（application.logging）
LOGGING_PATH=logs
LOGGING_LEVEL=info
```

> `.env` 不是启动的必要文件：项目没有 `.env` 时运行时静默跳过加载（不会报错），
> 应用回落到各配置项默认值。需要覆盖默认值时再创建即可。

### 配置类示例

创建 `src/attributes/AppConfiguration.php`：

```php
<?php
declare(strict_types=1);

namespace App\attributes;

use App\service\GreetingService;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function greetingService(): GreetingService
    {
        return new GreetingService("Hello from service!");
    }
}
```

在容器配置中注册：

```php
// src/container.php
return [
    'component_scan' => [
        'App\\',
    ],
    'configuration' => [
        \App\attributes\AppConfiguration::class,
    ],
];
```

::: tip 配置类 vs 组件扫描
- **组件扫描**: 自动发现带有 `#[Component]` 的类
- **配置类**: 使用 `#[Bean]` 方法定义复杂的依赖关系
:::

### 使用依赖注入

创建服务类 `src/service/GreetingService.php`：

```php
<?php
declare(strict_types=1);

namespace App\service;

use kuiper\di\attribute\Service;


#[Service]
class GreetingService
{
    public function __construct(
        private string $message = "Hello!"
    ) {}

    public function greet(string $name): string
    {
        return sprintf("%s %s!", $this->message, $name);
    }
}
```

在控制器中使用：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\service\GreetingService;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class HelloController extends AbstractController
{
    use ControllerTrait;

    public function __construct(
        private GreetingService $greetingService
    ) {}

    #[GetMapping("/service/{name}")]
    public function serviceGreet(string $name): ResponseInterface
    {
        return $this->json(['message' => $this->greetingService->greet($name)]);
    }
}
```

::: tip 依赖注入的优势
- **松耦合**: 服务之间通过接口通信，不直接依赖具体实现
- **可测试**: 可以轻松 mock 依赖进行单元测试
- **可维护**: 依赖关系清晰，便于理解和修改
:::

## 运行应用的其他方式

### 使用 Swoole 服务器（推荐用于生产）

```bash
# 确保 Swoole 扩展已安装
php -m | grep swoole

# 启动 Swoole 常驻进程（端口由 SWOOLE_PORT 控制，默认 8080）
SERVER_MODE=swoole php public/index.php
```

访问 `http://localhost:8080` 查看应用。

### 使用 Docker

创建 `Dockerfile`：

```dockerfile
FROM php:8.2-cli

RUN apt-get update && apt-get install -y \
    git unzip \
    && docker-php-ext-install pcntl

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader

COPY . .

EXPOSE 8080
CMD ["php", "-S", "0.0.0.0:8080", "-t", "public", "vendor/autoload_runtime.php"]
```

构建并运行：

```bash
docker build -t my-app .
docker run -p 8080:8080 my-app
```

## 下一步学习

恭喜您已成功创建并运行了第一个 Kuiper 应用！接下来您可以：

- 📁 [项目结构](/guide/project-structure.md) - 深入了解项目组织
- 💡 [依赖注入](/concepts/dependency-injection.md) - 理解 DI 容器原理
- 🏷️ [属性系统](/concepts/attributes.md) - 学习 PHP 8 属性的使用
- 🔄 [应用生命周期](/concepts/application-lifecycle.md) - 了解应用启动流程

::: tip 学习建议
建议按照以下顺序学习：
1. 先理解项目结构和配置
2. 学习依赖注入和属性系统
3. 掌握 Web 框架的使用
4. 探索 RPC 和其他高级功能
:::

## 故障排查

### 问题：访问页面显示 404

**可能原因**：
- 路由配置不正确
- 控制器未注册到容器

**解决方案**：
```bash
# 检查容器配置
cat src/container.php

# 确保组件扫描包含控制器命名空间
# 确保控制器使用了 #[Controller]
```

### 问题：自动加载失败

**可能原因**：
- Composer 依赖未安装
- 命名空间与目录结构不匹配

**解决方案**：
```bash
# 重新安装依赖
composer install

# 重新生成自动加载
composer dump-autoload
```

### 问题：环境变量未生效

**可能原因**：
- `.env` 文件未创建（缺失时运行时静默跳过加载，不报错、变量回落默认值）
- `.env` 文件位置不正确

**解决方案**：
```bash
# 确保 .env 文件在项目根目录
ls -la .env

# 检查 .env 文件格式
cat .env
```
