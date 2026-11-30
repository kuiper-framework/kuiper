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

- [x] 安装了 PHP 8.1 或更高版本
- [x] 安装了 Composer 2.x
- （可选）已完成 [安装指南](/guide/installation.md)

::: tip 检查环境
运行以下命令检查您的环境：
```bash
php -v      # 应显示 PHP 8.1+
composer -V # 应显示 Composer 2.x
```
:::

## 创建项目

### 步骤 1: 使用 Composer 创建项目

```bash
# 创建名为 my-app 的 Kuiper 应用
composer create-project kuiper/app my-app

# 进入项目目录
cd my-app
```

::: details 项目创建过程
Composer 将会：
1. 下载 Kuiper 框架及其依赖
2. 创建标准的项目目录结构
3. 生成必要的配置文件
4. 安装示例代码

整个过程大约需要 1-2 分钟，取决于网络速度。
:::

### 步骤 2: 查看项目结构

```bash
# 查看项目目录
tree -L 2 -a
```

您的项目结构应该如下：

```
my-app/
├── src/                        # 应用源代码
│   ├── Application.php        # 应用入口类
│   ├── config.php             # 应用配置文件
│   ├── container.php          # 容器配置文件
│   ├── attributes/            # 组件和配置类
│   │   └── AppConfiguration.php
│   └── controller/            # 控制器目录
├── public/                     # 公开目录
│   ├── index.php             # 前端控制器
│   └── .htaccess             # Apache 重写规则
├── logs/                      # 日志目录
├── tests/                     # 测试目录
├── vendor/                    # Composer 依赖
├── .env.example              # 环境变量示例
├── .gitignore                # Git 忽略文件
├── composer.json              # Composer 配置
└── phpunit.xml               # PHPUnit 配置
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

#[Controller]              // 标记为 Web 控制器（已继承 Component）
class HelloController
{
    #[GetMapping("/")]     // 定义路由：GET /
    public function index(): string
    {
        return "Hello, World!";
    }

    #[GetMapping("/hello/{name}")]  // 带参数的路由
    public function greet(string $name): string
    {
        return sprintf("Hello, %s!", $name);
    }
}
```

::: details 代码解释
- `declare(strict_types=1)`: 启用严格类型模式
- `#[Controller]`: 标记此类为 Web 控制器（已继承 Component）
- `#[GetMapping("/")]`: 定义路由，响应 GET 请求
- 路径参数 `{name}` 会自动注入到方法参数中
:::

### 步骤 4: 注册控制器

编辑 `src/container.php` 文件，添加组件扫描：

```php
<?php
return [
    // 扫描控制器所在的命名空间
    'component_scan' => [
        'App\\controller',
        'App\\attributes',
    ],
    // 应用自己的配置类；框架组件（Web / RPC / 缓存等）由自动装配清单接管，
    // 无需在这里列出
    'configuration' => [
        \App\attributes\AppConfiguration::class,
    ],
];
```

::: tip 组件扫描
`component_scan` 会自动扫描指定命名空间下的带有 `#[Component]` 属性的类，并将它们注册到容器中。这样您就不需要手动注册每个组件。
:::

### 步骤 5: 配置应用

编辑 `src/config.php` 文件：

```php
<?php
return [
    'application' => [
        'name' => env('APP_NAME', 'my-app'),
        'debug' => env('APP_DEBUG', true),
    ],
    // Web 框架配置
    'web' => [
        'router_cache_path' => env('ROUTER_CACHE_PATH', __DIR__ . '/../runtime/router'),
    ],
];
```

### 步骤 6: 启动开发服务器

```bash
# 使用 PHP 内置服务器
php -S localhost:8000 -t public
```

::: details 服务器选项
- **PHP 内置服务器**: 适合开发环境，无需额外安装
- **Swoole 服务器**: 适合生产环境，性能更高（需要安装 Swoole 扩展）
:::

### 步骤 7: 访问应用

打开浏览器或使用 curl 访问：

```bash
# 访问首页
curl http://localhost:8000/
# 输出: Hello, World!

# 访问带参数的路由
curl http://localhost:8000/hello/Kuiper
# 输出: Hello, Kuiper!
```

::: tip 验证成功
如果看到 "Hello, World!" 输出，说明您的 Kuiper 应用已成功运行！
:::

## 常用配置示例

### 环境变量配置

创建 `.env` 文件（从 `.env.example` 复制）：

```bash
# .env
APP_NAME=my-app
APP_ENV=development
APP_DEBUG=true
LOGGING_PATH=logs
```

### 配置类示例

创建 `src/attributes/AppConfiguration.php`：

```php
<?php
declare(strict_types=1);

namespace App\attributes;

use App\service\GreetingService;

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
        'App\\controller',
        'App\\attributes',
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
namespace App\controller;

use App\service\GreetingService;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]
class HelloController
{
    public function __construct(
        private GreetingService $greetingService
    ) {}

    #[GetMapping("/service/{name}")]
    public function serviceGreet(string $name): string
    {
        return $this->greetingService->greet($name);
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

# 启动 Swoole 服务器
php bin/swoole-server.php
```

访问 `http://localhost:8080` 查看应用。

### 使用 Docker

创建 `Dockerfile`：

```dockerfile
FROM php:8.2-cli

RUN apt-get update && apt-get install -y \
    git unzip \
    && docker-php-ext-install json mbstring

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader

COPY . .

EXPOSE 8080
CMD ["php", "-S", "localhost:8080", "-t", "public"]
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
- `.env` 文件未创建
- `.env` 文件位置不正确

**解决方案**：
```bash
# 确保 .env 文件在项目根目录
ls -la .env

# 检查 .env 文件格式
cat .env
```
