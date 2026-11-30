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

使用 Composer 创建的 Kuiper 应用具有以下结构：

```
my-app/
├── src/                        # 应用源代码
│   ├── Application.php        # 应用入口类
│   ├── config.php             # 应用配置文件
│   ├── container.php          # 容器配置文件
│   ├── attributes/            # 组件和配置类目录
│   │   └── AppConfiguration.php
│   ├── controller/            # 控制器目录
│   ├── service/               # 服务类目录
│   ├── repository/            # 仓储/数据访问目录
│   ├── model/                 # 数据模型目录
│   └── dto/                   # 数据传输对象目录
├── public/                     # 公开访问目录
│   ├── index.php             # 前端控制器（应用入口）
│   └── .htaccess             # Apache URL 重写规则
├── config/                     # 配置文件目录（可选）
├── logs/                      # 日志文件目录
│   ├── app.log               # 应用日志
│   └── error.log             # 错误日志
├── tests/                     # 测试目录
│   ├── unit/                 # 单元测试
│   ├── integration/          # 集成测试
│   └── TestCase.php          # 测试基类
├── runtime/                   # 运行时生成文件
│   ├── router/               # 路由缓存
│   └── cache/                # 缓存文件
├── vendor/                    # Composer 依赖（不要修改）
├── bin/                       # 命令行脚本目录
│   └── console.php           # 控制台命令入口
├── .env                       # 环境变量（不提交到版本控制）
├── .env.example              # 环境变量示例
├── .gitignore                # Git 忽略文件配置
├── composer.json              # Composer 依赖配置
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

### Application.php

应用入口类，负责初始化应用和启动服务。

```php
<?php
declare(strict_types=1);

use kuiper\Application;

// 创建应用实例
$app = Application::create([
    'application' => [
        'config_file' => __DIR__ . '/config.php',
        'container_config' => __DIR__ . '/container.php',
    ]
]);

// 运行应用
$app->run();
```

::: tip Application::create() 参数
`Application::create()` 接受一个配置数组：
- `config_file`: 应用配置文件路径
- `container_config`: 容器配置文件路径
- `base_path`: 应用基础路径（可选）
:::

### config.php

应用配置文件，定义应用级别的配置项。

```php
<?php
declare(strict_types=1);

use kuiper\hal\config\HalConfig;

return [
    // 应用基础配置
    'application' => [
        'name' => env('APP_NAME', 'my-app'),
        'debug' => env('APP_DEBUG', false),
        'env' => env('APP_ENV', 'production'),
    ],

    // 日志配置
    'logging' => [
        'path' => env('LOGGING_PATH', __DIR__ . '/../logs'),
        'level' => env('LOGGING_LEVEL', 'info'),
    ],

    // 缓存配置
    'cache' => [
        'default' => env('CACHE_DRIVER', 'redis'),
        'stores' => [
            'redis' => [
                'host' => env('REDIS_HOST', '127.0.0.1'),
                'port' => env('REDIS_PORT', 6379),
            ],
        ],
    ],

    // 数据库配置
    'database' => [
        'default' => env('DB_CONNECTION', 'mysql'),
        'connections' => [
            'mysql' => [
                'host' => env('DB_HOST', '127.0.0.1'),
                'port' => env('DB_PORT', 3306),
                'database' => env('DB_DATABASE'),
                'username' => env('DB_USERNAME'),
                'password' => env('DB_PASSWORD'),
            ],
        ],
    ],
];
```

::: warning 配置安全
不要在 `config.php` 中硬编码敏感信息（如密码、密钥）。使用环境变量并通过 `.env` 文件提供。
:::

### container.php

容器配置文件，定义依赖注入容器的行为。

```php
<?php
declare(strict_types=1);

return [
    // 组件扫描：自动发现带有 #[Component] 的类
    'component_scan' => [
        'App\\controller',     // 扫描控制器
        'App\\service',        // 扫描服务
        'App\\repository',     // 扫描仓储
        'App\\attributes',     // 扫描配置类
    ],

    // 配置类：使用 #[Bean] 方法定义复杂依赖
    'configuration' => [
        \App\attributes\AppConfiguration::class,
        \kuiper\web\WebConfiguration::class,
        \kuiper\logger\LoggerConfiguration::class,
        \kuiper\cache\CacheConfiguration::class,
    ],

    // 接口绑定（可选）
    'interfaces' => [
        // 将接口绑定到具体实现
        App\service\UserServiceInterface::class => App\service\UserService::class,
    ],
];
```

::: tip 组件扫描 vs 配置类
- **组件扫描**: 适用于简单的、使用默认构造的组件
- **配置类**: 适用于需要复杂初始化逻辑或依赖其他服务的组件
:::

### public/index.php

前端控制器，所有 HTTP 请求的入口点。

```php
<?php
declare(strict_types=1);

use kuiper\Application;
use Psr\Http\Server\RequestHandlerInterface;

// 定义应用路径
define('APP_PATH', dirname(__DIR__));

// 加载 Composer 自动加载
require_once APP_PATH . '/vendor/autoload_runtime.php';

// 创建容器并获取请求处理器
return function () {
    return Application::create([
        'application' => [
            'config_file' => APP_PATH . '/src/config.php',
            'container_config' => APP_PATH . '/src/container.php',
        ]
    ])->getContainer()->get(RequestHandlerInterface::class);
};
```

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
APP_NAME=my-app
APP_ENV=development
APP_DEBUG=true
LOGGING_PATH=logs

# 数据库
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=my_app
DB_USERNAME=root
DB_PASSWORD=secret

# Redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379

# 缓存
CACHE_DRIVER=redis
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
        <env name="APP_DEBUG" value="true"/>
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
        "php": "^8.1",
        "kuiper/kuiper": "^1.0"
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
