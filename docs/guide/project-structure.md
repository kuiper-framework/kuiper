# 项目结构

Kuiper 应用遵循标准的 PHP 项目结构，同时提供了灵活的组织方式以适应不同规模的应用。

::: tip 设计原则
Kuiper 的项目结构设计遵循以下原则：
- **约定优于配置**: 使用标准的目录结构和命名约定
- **灵活性**: 支持多种组织方式，适应不同项目需求
- **可扩展性**: 易于添加新功能和模块
- **可测试性**: 天然支持单元测试和集成测试
:::

## 标准目录结构

典型的 Kuiper 应用结构如下：

```
my-app/
├── public/                     # 公开访问目录
│   ├── index.php             # 前端控制器（应用入口）
│   └── .htaccess             # Apache URL 重写规则
├── src/                        # 应用源代码
│   ├── config.php             # 应用配置文件（默认路径，可用 APP_CONFIG_FILE 覆盖）
│   ├── container.php          # 容器配置文件（默认路径，可用 APP_CONTAINER_CONFIG 覆盖）
│   ├── controller/            # 控制器目录
│   ├── service/               # 服务类目录
│   ├── repository/            # 仓储/数据访问目录
│   ├── model/                 # 数据模型目录
│   ├── dto/                   # 数据传输对象目录
│   └── attributes/            # 配置类目录（#[Configuration] / #[Bean]）
├── logs/                      # 日志文件目录
│   ├── default.log            # 应用日志
│   └── error.log              # 错误日志
├── tests/                     # 测试目录
│   ├── unit/                  # 单元测试
│   ├── integration/           # 集成测试
│   └── TestCase.php           # 测试基类
├── runtime/                   # 运行时生成文件（元数据缓存、代理类等）
├── vendor/                    # Composer 依赖（不要修改）
├── .env                       # 环境变量（不提交到版本控制）
├── .env.example              # 环境变量示例
├── .gitignore                # Git 忽略文件配置
├── composer.json              # Composer 依赖配置（含运行时入口声明）
├── composer.lock              # Composer 锁定文件
└── phpunit.xml               # PHPUnit 测试配置
```

::: details 目录权限
生产环境中，确保以下目录可写：
- `logs/` - 日志文件
- `runtime/` - 缓存和临时文件
```bash
chmod -R 755 logs runtime
chown -R www-data:www-data logs runtime  # Linux
```
:::

## 核心文件详解

### composer.json（运行时入口声明）

Kuiper 采用 [Symfony Runtime](https://symfony.com/doc/current/runtime.html) 风格的启动方式。
`composer.json` 的 `extra.runtime` 声明入口类，框架据此加载运行时并生成
`vendor/autoload_runtime.php`。Kuiper 按组件独立发包，按需引入子包：

```json
{
    "require": {
        "php": ">=8.1",
        "kuiper/runtime": "^0.9",
        "kuiper/web": "^0.9",
        "nyholm/psr7": "^1"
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
```

### public/index.php

前端控制器，所有 HTTP 请求的唯一入口。文件返回一个闭包，接收装配完成的容器，
返回一个 PSR-15 请求处理器：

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

本地开发与各运行模式的启动命令：

```bash
# PHP 内置服务器（开发）
php -S 127.0.0.1:8000 -t public vendor/autoload_runtime.php

# Swoole 常驻进程（生产）
SERVER_MODE=swoole php public/index.php
```

::: tip 运行模式
同一个应用无需修改代码即可运行在三种模式：内置服务器/FPM、Swoole（`SERVER_MODE=swoole`，
端口由 `SWOOLE_PORT` 控制，默认 8080）、FrankenPHP（`SERVER_MODE=frankenphp`）。
请求生命周期事件在三种模式下语义一致。
:::

### config.php

应用配置文件，定义应用级别的配置项。**注意：所有配置必须放在 `application` 键下**，
框架只读取 `application.*` 子树，顶层散写的配置会被静默忽略。
`application.env` 与 `application.name` 由运行时自动注入（分别取 `APP_ENV`（默认 `dev`）与
`APP_NAME`），无需手写。

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        // 日志配置（application.logging）
        'logging' => [
            'path' => env('LOGGING_PATH', __DIR__.'/../logs'),
            'loggers' => [
                'root' => [
                    'level' => env('LOGGING_LEVEL', 'info'),
                ],
            ],
        ],

        // 缓存配置（application.cache）
        'cache' => [
            'lifetime' => (int) env('CACHE_LIFETIME', '0'),
            'file' => [
                'enabled' => true,
                'dir' => __DIR__.'/../runtime/cache',
            ],
        ],

        // Redis 连接（application.redis，缓存与框架其他组件共用）
        'redis' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_PORT', '6379'),
            'password' => env('REDIS_PASSWORD'),
        ],

        // 数据库配置（application.database）
        'database' => [
            'driver' => env('DB_DRIVER', 'mysql'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => (int) env('DB_PORT', '3306'),
            'name' => env('DB_NAME'),
            'user' => env('DB_USER'),
            'password' => env('DB_PASSWORD'),
        ],
    ],
];
```

::: warning 配置安全
不要在 `config.php` 中硬编码敏感信息（如密码、密钥）。使用环境变量并通过 `.env` 文件提供。
:::

### container.php

容器配置文件，定义组件扫描范围。框架各组件包通过 `extra.kuiper.configuration`
自动注册配置类，因此通常**只需声明组件扫描**；`configuration` 键仅在需要覆盖或调整顺序时使用。

```php
<?php
declare(strict_types=1);

return [
    // 组件扫描：自动发现带 #[Component] / #[Service] / #[Configuration] 的类
    'component_scan' => [
        'App\\',               // 扫描整个 App 命名空间
    ],

    // 可选：显式追加或调整配置类顺序（框架内置配置类已自动装配）
    'configuration' => [
        \App\attributes\AppConfiguration::class,
    ],
];
```

::: tip 组件扫描 vs 配置类
- **组件扫描**：适用于使用默认构造的组件，容器自动完成装配
- **配置类**：在类上标 `#[Configuration]`，用 `#[Bean]` 方法定义复杂依赖；
  接口到实现的绑定用 `#[Component]` 标注实现类，再由构造函数按接口类型注入
:::

## 目录组织策略

### 策略一：按功能分层（Layered Architecture）

适合中小型应用，按职责分层组织代码。

```
src/
├── controller/          # 控制器层：处理 HTTP 请求
│   ├── UserController.php
│   └── OrderController.php
├── service/             # 服务层：业务逻辑
│   ├── UserService.php
│   └── OrderService.php
├── repository/          # 数据访问层：数据库操作
│   ├── UserRepository.php
│   └── OrderRepository.php
├── model/               # 数据模型：领域实体
│   ├── User.php
│   └── Order.php
├── dto/                 # 数据传输对象：API 数据结构
│   ├── CreateUserRequest.php
│   └── OrderResponse.php
└── exception/           # 自定义异常
    └── ValidationException.php
```

::: details 各层职责
- **Controller 层**: 接收请求、调用服务、返回响应
- **Service 层**: 业务逻辑、事务管理、协调多个 Repository
- **Repository 层**: 数据访问、CRUD 操作
- **Model 层**: 领域模型、业务规则
- **DTO 层**: 请求/响应数据结构、验证规则
:::

**优点**：
- 职责清晰，易于理解
- 便于团队协作（不同人负责不同层）
- 符合传统的 MVC 模式

**缺点**：
- 层与层之间可能产生过多依赖
- 对于复杂业务，可能导致"贫血模型"

### 策略二：按模块分组（Modular Architecture）

适合大型应用，按业务领域组织代码。

```
src/
├── User/                    # 用户模块
│   ├── UserController.php
│   ├── UserService.php
│   ├── UserRepository.php
│   ├── User.php             # 领域模型
│   ├── DTOs/                # 模块专属 DTO
│   │   ├── CreateUserRequest.php
│   │   └── UserResponse.php
│   └── Exceptions/          # 模块专属异常
│       └── UserNotFoundException.php
├── Order/                   # 订单模块
│   ├── OrderController.php
│   ├── OrderService.php
│   ├── OrderRepository.php
│   ├── Order.php
│   ├── DTOs/
│   │   ├── CreateOrderRequest.php
│   │   └── OrderResponse.php
│   └── Exceptions/
│       └── OrderValidationException.php
└── Shared/                  # 共享组件
    ├── Controller/          # 基础控制器
    ├── Service/             # 通用服务
    └── Utils/               # 工具类
```

::: tip 模块独立性
每个模块应该是相对独立的，具有：
- 自己的控制器、服务、仓储
- 自己的领域模型和 DTO
- 清晰的模块间接口
- 最小化的外部依赖
:::

**优点**：
- 高内聚、低耦合
- 易于维护和扩展
- 支持团队并行开发（不同团队负责不同模块）
- 适合微服务拆分

**缺点**：
- 初期需要更多的规划
- 可能存在代码重复（可通过 Shared 模块解决）

### 策略三：混合方式

结合两种策略的优点。

```
src/
├── controller/              # 所有控制器（统一管理路由）
│   ├── UserController.php
│   └── OrderController.php
├── User/                    # 用户相关（业务逻辑）
│   ├── UserService.php
│   ├── UserRepository.php
│   ├── User.php
│   └── DTOs/
├── Order/                   # 订单相关
│   ├── OrderService.php
│   ├── OrderRepository.php
│   ├── Order.php
│   └── DTOs/
└── Shared/                  # 共享组件
    ├── BaseRepository.php
    ├── BaseService.php
    └── Validators/
```

::: tip 选择建议
- 小型应用（< 10 个表）：使用策略一（按功能分层）
- 中型应用（10-30 个表）：使用策略三（混合方式）
- 大型应用（> 30 个表）：使用策略二（按模块分组）
:::

## 配置文件

### 环境变量配置

使用 `.env` 文件管理环境特定配置（不提交到版本控制）。

```bash
# .env
APP_ENV=dev
APP_NAME=my-app

# 日志（application.logging）
LOGGING_PATH=logs
LOGGING_LEVEL=info

# 数据库（application.database）
DB_DRIVER=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=my_app
DB_USER=root
DB_PASSWORD=secret

# Redis 连接（application.redis）
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=

# 缓存（application.cache）
# 逗号分隔的驱动简写：memory / file / redis，等价于开启对应驱动的 CACHE_*_ENABLED
CACHE_IMPLEMENTATION=memory,file
CACHE_LIFETIME=0
```

::: tip .env.example
始终提供 `.env.example` 文件，列出所有可配置的环境变量及其默认值。
:::

### 测试配置

在 `phpunit.xml` 中配置测试环境。

```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php"
         colors="true">
    <testsuites>
        <testsuite name="unit">
            <directory>tests/unit</directory>
        </testsuite>
        <testsuite name="integration">
            <directory>tests/integration</directory>
        </testsuite>
    </testsuites>

    <php>
        <env name="APP_ENV" value="testing"/>
        <env name="LOGGING_PATH" value="tests/logs"/>
    </php>
</phpunit>
```

### Composer 配置

`composer.json` 定义项目依赖和自动加载。

```json
{
    "name": "my/app",
    "description": "My Kuiper Application",
    "type": "project",
    "require": {
        "php": ">=8.1",
        "kuiper/runtime": "^0.9",
        "kuiper/web": "^0.9",
        "nyholm/psr7": "^1"
    },
    "require-dev": {
        "phpunit/phpunit": "^10.0",
        "squizlabs/php_codesniffer": "^3.0"
    },
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    },
    "autoload-dev": {
        "psr-4": {
            "App\\Tests\\": "tests/"
        }
    },
    "extra": {
        "runtime": {
            "class": "kuiper\\runtime\\Runtime"
        }
    },
    "scripts": {
        "test": "phpunit",
        "cs-check": "phpcs --standard=PSR12 src/",
        "cs-fix": "phpcbf --standard=PSR12 src/"
    }
}
```

## 文件命名约定

### 类文件

- 使用 PascalCase（大驼峰）
- 与类名完全一致
- 位于与命名空间匹配的目录中

```php
// 文件: src/service/UserService.php
namespace App\service;

class UserService
{
    // ...
}
```

### 配置文件

- 使用小写字母和下划线
- 配置类使用 PascalCase

```
config.php                    # 应用配置
container.php                 # 容器配置
AppConfiguration.php          # 配置类
```

### 测试文件

- 类名 + Test 后缀
- 与被测试类相同的目录结构（在 tests/ 下）

```php
// 文件: tests/unit/service/UserServiceTest.php
namespace App\Tests\unit\service;

use App\service\UserService;

class UserServiceTest extends \PHPUnit\Framework\TestCase
{
    // ...
}
```

## 下一步

了解了项目结构后，您可以：

- 💡 [依赖注入](/concepts/dependency-injection.md) - 深入理解 DI 容器
- 🏷️ [属性系统](/concepts/attributes.md) - 学习 PHP 8 属性的使用
- 🔄 [应用生命周期](/concepts/application-lifecycle.md) - 了解应用如何启动
- ⚙️ [配置系统](/concepts/configuration.md) - 掌握高级配置技巧
