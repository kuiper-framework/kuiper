# 配置系统

Kuiper 框架提供了灵活的配置系统，支持应用级配置、模块配置、环境变量配置和动态配置更新。

::: tip 配置系统概述
Kuiper 的配置系统分为两个层面：
1. **应用配置（config.php）**：定义应用运行时配置（数据库、缓存、日志等）
2. **容器配置（container.php）**：定义依赖注入容器行为（组件扫描、配置类）
:::

## 是什么

### config.php 的作用

`config.php` 是应用的主配置文件，定义应用运行时需要的各种配置项。

**作用**：
- 定义应用基础信息（名称、调试模式等）
- 配置数据库连接
- 配置缓存系统
- 配置日志系统
- 配置 Web 框架
- 配置 RPC 客户端

### container.php 的作用

`container.php` 是容器的配置文件，定义依赖注入容器的行为。

**作用**：
- 配置组件扫描
- 注册配置类
- 定义接口绑定
- 设置容器选项

### 配置类的自动装配

组件配置类**不需要**手工列全：kuiper 与各库包在自己的 `composer.json` 里声明
`extra.kuiper`，运行时（`kuiper\runtime\AutoConfigurationLoader`）从
`vendor/composer/installed.json` 聚合所有已安装包的声明，自动装配——
类似 Spring Boot 的 autoconfigure，装了包即生效，不修改任何文件：

```json
{
    "extra": {
        "kuiper": {
            "configuration": ["Acme\\GreetingConfiguration"],
            "component-scan": ["Acme\\"]
        }
    }
}
```

规则：

- `kuiper\` 前缀的配置类排最前（框架默认装配），第三方按包名排序，应用自身声明排最后；
- 配置类是否真正生效仍由 `#[ConditionalOnClass]` 等运行时条件过滤——依赖的可选包
  未安装时整体跳过；
- `container.php` 显式列出的 `configuration` 排在自动清单之后（可覆盖框架默认），
  且同名类不会从自动清单重复加载；
- 聚合结果缓存在系统临时目录，`composer.json` / `installed.json` 变化时自动失效；
  设环境变量 `AUTO_CONFIGURATION_ENABLED=false` 可整体关闭。

`container.php` 因此可以只保留应用自身的 `component_scan`，
确需覆盖框架默认时再显式列出 `configuration`。

#### 实现位置与排查

| 环节 | 位置 |
|---|---|
| 实现 | `kuiper/runtime/src/AutoConfigurationLoader.php` |
| 调用 | `kuiper/runtime/src/Runtime.php`（构建容器前） |
| 聚合来源 | 根 `composer.json` 的 `extra.kuiper` + `vendor/composer/installed.json` 中每个已安装包的 `extra.kuiper` |
| 聚合缓存 | 系统临时目录下的 `kuiper-auto-configuration-<hash>.php` |

排查某个配置类为什么没被装配：

1. 看该包的 `composer.json` 是否声明了 `extra.kuiper.configuration`；
2. 确认 `composer update` 更新了 `vendor/composer/installed.json`
   （新增依赖后必须 update，installed.json 里的 extra 才会变）；
3. 删除系统临时目录下的 `kuiper-auto-configuration-*.php`，或设
   `AUTO_CONFIGURATION_ENABLED=false` 关闭自动装配做对照；
4. 配置类被发现了但没生效，多半是 `#[ConditionalOnClass]` 等运行时条件
   没满足（例如可选依赖未安装），这与自动装配无关。

### 两者的区别

| 特性 | config.php | container.php |
|------|------------|---------------|
| **用途** | 应用运行时配置 | 容器行为配置 |
| **内容** | 数据库、缓存、日志等 | 组件扫描、配置类 |
| **格式** | 返回配置数组 | 返回容器配置数组 |
| **环境变量** | 支持 env() 替换 | 不支持 |
| **优先级** | 可被环境变量覆盖 | 固定值 |

## 配置类型

### 应用配置

应用配置以 `application` 为根键，包含应用级别的配置项。

```php
<?php
// src/config.php
return [
    'application' => [
        'name' => env('APP_NAME', 'my-app'),
        'debug' => env('APP_DEBUG', false),
        'env' => env('APP_ENV', 'production'),
    ],
];
```

**常用应用配置项**：

| 配置项 | 说明 | 默认值 |
|--------|------|--------|
| `name` | 应用名称 | `app` |
| `debug` | 调试模式 | `false` |
| `env` | 运行环境 | `production` |

### 模块配置

各个功能模块有独立的配置命名空间。

#### 日志配置

```php
<?php
return [
    'logging' => [
        'path' => env('LOGGING_PATH', __DIR__ . '/../logs'),
        'level' => env('LOGGING_LEVEL', 'info'),
        'sample_rate' => 1.0,
    ],
];
```

#### 缓存配置

```php
<?php
return [
    'cache' => [
        'default' => env('CACHE_DRIVER', 'redis'),
        'stores' => [
            'redis' => [
                'host' => env('REDIS_HOST', '127.0.0.1'),
                'port' => env('REDIS_PORT', 6379),
                'database' => env('REDIS_DATABASE', 0),
            ],
            'array' => [
                'driver' => 'array',
            ],
        ],
    ],
];
```

#### Web 配置

```php
<?php
return [
    'web' => [
        'router_cache_path' => env('ROUTER_CACHE_PATH', __DIR__ . '/../runtime/router'),
        'log_sample_rate' => 0.1,
    ],
];
```

::: tip 模块配置规范
每个模块的配置都以模块名为键，如 `logging`、`cache`、`web` 等。模块配置通常有对应的 `*Configuration` 类来处理。
:::

### 环境变量配置

使用 `env()` 函数从环境变量读取配置。

```php
<?php
return [
    'database' => [
        'host' => env('DB_HOST', 'localhost'),
        'port' => env('DB_PORT', 3306),
        'database' => env('DB_DATABASE'),
        'username' => env('DB_USERNAME'),
        'password' => env('DB_PASSWORD'),
    ],
];
```

::: tip 环境变量命名规范
- 使用大写字母和下划线
- 使用前缀区分不同服务（如 `DB_`、`REDIS_`）
- 提供合理的默认值
:::

## 环境变量

### 使用方式

**基本用法**：

```php
<?php
$apiKey = env('API_KEY');  // 必需
$debug = env('APP_DEBUG', false);  // 可选，默认 false
```

**嵌套配置**：

```php
<?php
return [
    'smtp' => [
        'host' => env('SMTP_HOST', 'localhost'),
        'port' => env('SMTP_PORT', 587),
        'username' => env('SMTP_USERNAME'),
        'password' => env('SMTP_PASSWORD'),
    ],
];
```

### .env 文件支持

Kuiper 支持 `.env` 文件来管理环境变量。

```bash
# .env
APP_NAME=my-app
APP_ENV=development
APP_DEBUG=true
LOGGING_PATH=logs

# 数据库
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=my_app
DB_USERNAME=root
DB_PASSWORD=secret

# Redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_DATABASE=0
```

::: tip .env 文件位置
`.env` 文件应该放在项目根目录，与 `src/` 目录同级。不要将 `.env` 文件提交到版本控制系统。
:::

### 环境变量替换语法

**简单替换**：

```php
<?php
'host' => env('DB_HOST', 'localhost')
```

**类型转换**：

```php
<?php
'debug' => env('APP_DEBUG', false),  // 布尔值
'port' => env('DB_PORT', 3306),      // 整数
'timeout' => env('TIMEOUT', 30.0),   // 浮点数
```

**数组值**：

```php
<?php
'allowed_hosts' => env('ALLOWED_HOSTS', 'localhost,127.0.0.1'),
// 使用时需要拆分：
// explode(',', $config['allowed_hosts'])
```

## 配置值来源

配置值按以下方式确定：

1. **config.php 中使用 env() 函数**：配置文件是配置的主要来源
2. **env() 函数的行为**：如果环境变量存在则使用，否则使用提供的默认值
3. **Configuration 类的默认值**：框架模块提供的默认配置

```php
<?php
// config.php 中定义配置
return [
    'application' => [
        // env() 函数：环境变量存在则使用，否则使用默认值 false
        'debug' => env('APP_DEBUG', false),
    ],
];

// 实际行为：
// - 有 APP_DEBUG 环境变量 → 使用环境变量的值
// - 无 APP_DEBUG 环境变量 → 使用默认值 false
```

::: warning 配置值的确定方式
环境变量**不是**独立于配置文件的配置来源。所有配置值都在 `config.php` 中定义，`env()` 函数是**在配置文件中**读取环境变量的方式。

```php
// ❌ 错误理解：环境变量会覆盖配置文件
// 环境变量不会自动覆盖任何配置

// ✅ 正确理解：配置文件中使用 env() 来读取环境变量
'debug' => env('APP_DEBUG', false)  // 在配置文件中定义，通过 env() 读取环境变量
```
:::

::: tip 配置最佳实践
- 将所有配置值都在 `config.php` 中明确定义
- 使用 `env()` 函数为敏感或环境相关的配置提供灵活性
- `env()` 的第二个参数是默认值，当环境变量不存在时使用
- 使用 `.env.example` 文件记录需要的环境变量
:::

### 配置加载过程

```mermaid
graph TD
    A[读取 .env 文件] --> B[加载 config.php]
    B --> C[执行 env 函数调用]
    C --> D[生成最终配置]
    E[Configuration 类默认值] --> D

    style A fill:#e3f2fd
    style D fill:#c8e6c9
```

### 环境特定配置

为不同环境提供不同的配置。

**方式 1: 环境变量**

```bash
# .env.development
APP_ENV=development
APP_DEBUG=true
DB_HOST=localhost

# .env.production
APP_ENV=production
APP_DEBUG=false
DB_HOST=prod.example.com
```

**方式 2: 条件配置**

```php
<?php
return [
    'logging' => [
        'level' => env('APP_DEBUG') ? 'debug' : 'info',
    ],
];
```

## 配置示例

### config.php 示例

```php
<?php
declare(strict_types=1);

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
                'database' => env('REDIS_DATABASE', 0),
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

    // Web 配置
    'web' => [
        'router_cache_path' => env('ROUTER_CACHE_PATH', __DIR__ . '/../runtime/router'),
    ],
];
```

### container.php 示例

```php
<?php
declare(strict_types=1);

use kuiper\web\WebConfiguration;
use kuiper\logger\LoggerConfiguration;
use kuiper\cache\CacheConfiguration;
use App\attributes\AppConfiguration;

return [
    // 组件扫描：自动发现带 #[Component] 的类
    'component_scan' => [
        'App\\controller',
        'App\\service',
        'App\\repository',
        'App\\attributes',
    ],

    // 配置类：使用 #[Bean] 方法定义组件
    'configuration' => [
        // 应用配置类
        AppConfiguration::class,

        // 框架配置类
        WebConfiguration::class,
        LoggerConfiguration::class,
        CacheConfiguration::class,
    ],

    // 接口绑定（可选）
    'interfaces' => [
        // 将接口绑定到具体实现
        App\service\UserServiceInterface::class => App\service\UserService::class,
    ],
];
```

### 读取配置的代码

```php
<?php
use kuiper\di\attribute\Service;
use kuiper\helper\ConfigInterface;

#[Service]
class DatabaseService
{
    public function __construct(
        private ConfigInterface $config
    ) {}

    public function getConnection(): Connection
    {
        $host = $this->config->get('database.connections.mysql.host');
        $port = $this->config->get('database.connections.mysql.port');
        $database = $this->config->get('database.connections.mysql.database');

        return new Connection($host, $port, $database);
    }
}
```

::: tip 配置读取方式
- 通过注入 `ConfigInterface` 访问配置
- 使用点号分隔的路径访问嵌套配置
- 使用 `get()` 方法获取配置值，可提供默认值
:::

### 动态配置更新

某些情况下，需要在运行时更新配置。

```php
<?php
use kuiper\di\attribute\Service;
use kuiper\helper\ConfigInterface;

#[Service]
class CacheConfigurationService
{
    public function __construct(
        private ConfigInterface $config
    ) {}

    public function updateCacheTtl(int $ttl): void
    {
        // 更新缓存配置
        $this->config->set('cache.ttl', $ttl);
    }
}
```

::: warning 动态配置限制
- 不是所有配置都支持运行时更新
- 某些配置（如数据库连接）在启动后不能更改
- 动态配置应该在文档中明确说明
:::

## 最佳实践

### 配置分离

**原则**：将不同类型的配置分离到不同的文件或区域。

```php
<?php
return [
    // 应用配置
    'application' => [...],

    // 日志配置
    'logging' => [...],

    // 缓存配置
    'cache' => [...],

    // 数据库配置
    'database' => [...],
];
```

### 敏感信息处理

**原则**：永远不要在配置文件中硬编码敏感信息。

```php
<?php
// ❌ 错误：硬编码密码
return [
    'database' => [
        'password' => 'my_secret_password',  // 不要这样做！
    ],
];

// ✅ 正确：使用环境变量
return [
    'database' => [
        'password' => env('DB_PASSWORD'),
    ],
];
```

::: tip 敏感信息包括
- 数据库密码
- API 密钥
- 加密密钥
- 第三方服务凭证
- 用户隐私数据
:::

### 配置验证

**原则**：在应用启动时验证配置的有效性。

```php
<?php
#[Configuration]
class DatabaseConfiguration
{
    #[Bean]
    public function connection(ConfigInterface $config): Connection
    {
        $host = $config->get('database.connections.mysql.host');
        $database = $config->get('database.connections.mysql.database');

        // 验证必需配置
        if (empty($host)) {
            throw new \InvalidArgumentException('Database host is required');
        }

        if (empty($database)) {
            throw new \InvalidArgumentException('Database name is required');
        }

        return new Connection($host, $database);
    }
}
```

### 配置文档化

**原则**：为所有配置项提供清晰的文档。

```php
<?php
return [
    /**
     * 缓存配置
     *
     * - default: 默认缓存驱动 (redis, array, file)
     * - stores: 可用的缓存存储配置
     *   - redis: Redis 缓存配置
     *     - host: Redis 服务器地址
     *     - port: Redis 端口
     *     - database: Redis 数据库编号
     */
    'cache' => [
        'default' => env('CACHE_DRIVER', 'redis'),
        'stores' => [
            'redis' => [
                'host' => env('REDIS_HOST', '127.0.0.1'),
                'port' => env('REDIS_PORT', 6379),
                'database' => env('REDIS_DATABASE', 0),
            ],
        ],
    ],
];
```

## 完整示例

下面是一个完整的配置示例，展示各种配置场景。

### .env 文件

```bash
# .env.example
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
REDIS_DATABASE=0

# 缓存
CACHE_DRIVER=redis
```

### config.php 文件

```php
<?php
declare(strict_types=1);

return [
    'application' => [
        'name' => env('APP_NAME', 'my-app'),
        'debug' => env('APP_DEBUG', false),
        'env' => env('APP_ENV', 'production'),
    ],

    'logging' => [
        'path' => env('LOGGING_PATH', __DIR__ . '/../logs'),
        'level' => env('LOGGING_LEVEL', 'info'),
    ],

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

    'cache' => [
        'default' => env('CACHE_DRIVER', 'redis'),
        'stores' => [
            'redis' => [
                'host' => env('REDIS_HOST', '127.0.0.1'),
                'port' => env('REDIS_PORT', 6379),
                'database' => env('REDIS_DATABASE', 0),
            ],
        ],
    ],
];
```

### container.php 文件

```php
<?php
declare(strict_types=1);

use App\attributes\AppConfiguration;
use kuiper\web\WebConfiguration;
use kuiper\logger\LoggerConfiguration;
use kuiper\cache\CacheConfiguration;

return [
    'component_scan' => [
        'App\\controller',
        'App\\service',
        'App\\repository',
    ],

    'configuration' => [
        AppConfiguration::class,
        WebConfiguration::class,
        LoggerConfiguration::class,
        CacheConfiguration::class,
    ],
];
```

## PSR 标准集成

Kuiper 框架严格遵循 PHP-FIG（PHP Framework Interop Group）制定的 PSR 标准，确保代码的可互操作性和可维护性。

::: tip 为什么遵循 PSR 标准
PSR 标准让不同框架和库之间能够无缝协作。当您的代码遵循 PSR 标准时，可以轻松替换实现或与其他 PSR 兼容的库集成。
:::

### 框架遵循的 PSR 标准

| PSR 标准 | 说明 | 框架中的使用 |
|----------|------|--------------|
| **PSR-3** | 日志接口 | Logger 模块实现 |
| **PSR-6** | 缓存接口 | Cache 模块实现 |
| **PSR-11** | 容器接口 | DI 容器实现 |
| **PSR-14** | 事件分发 | Event 模块实现 |
| **PSR-15** | HTTP 中间件 | Web 框架中间件 |
| **PSR-7** | HTTP 消息 | Web 框架请求/响应 |

### PSR-3: 日志接口

PSR-3 定义了通用的日志记录接口。

```php
<?php
use kuiper\di\attribute\Service;
use Psr\Log\LoggerInterface;

#[Service]
class UserService
{
    public function __construct(
        private LoggerInterface $logger
    ) {}

    public function createUser(array $data): User
    {
        $this->logger->info('Creating user', ['email' => $data['email']]);

        try {
            $user = $this->repository->create($data);
            $this->logger->info('User created', ['id' => $user->getId()]);
            return $user;
        } catch (\Exception $e) {
            $this->logger->error('Failed to create user', [
                'email' => $data['email'],
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }
}
```

**日志级别**：
- `debug`: 详细的调试信息
- `info`: 有趣的事件
- `notice`: 正常但值得注意的事件
- `warning`: 出现异常但不是错误
- `error`: 运行时错误
- `critical`: 严重错误
- `alert`: 需要立即采取行动
- `emergency`: 系统不可用

### PSR-6: 缓存接口

PSR-6 定义了缓存池和缓存项的接口。

```php
<?php
use kuiper\di\attribute\Service;
use Psr\Cache\CacheItemPoolInterface;

#[Service]
class ProductService
{
    public function __construct(
        private CacheItemPoolInterface $cache
    ) {}

    public function getProduct(int $id): array
    {
        $item = $this->cache->getItem("product_{$id}");

        if ($item->isHit()) {
            return $item->get();
        }

        $product = $this->repository->find($id);

        $item->set($product);
        $item->expiresAfter(3600); // 1 小时
        $this->cache->save($item);

        return $product;
    }
}
```

**PSR-16: 简单缓存接口**（同时支持）：

```php
<?php
use kuiper\di\attribute\Service;
use Psr\SimpleCache\CacheInterface;

#[Service]
class DataService
{
    public function __construct(
        private CacheInterface $cache
    ) {}

    public function getData(string $key): array
    {
        if (!$this->cache->has($key)) {
            $data = $this->fetchFromApi($key);
            $this->cache->set($key, $data, 3600);
        }

        return $this->cache->get($key, []);
    }
}
```

### PSR-7: HTTP 消息接口

PSR-7 定义了 HTTP 请求和响应的接口。

```php
<?php
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Laminas\Diactoros\Response\JsonResponse;

#[Controller]
class UserController
{
    #[PostMapping("/users")]
    public function store(ServerRequestInterface $request): ResponseInterface
    {
        // 解析请求体
        $body = $request->getParsedBody();

        // 获取请求头
        $contentType = $request->getHeaderLine('Content-Type');

        // 获取查询参数
        $page = $request->getQueryParams()['page'] ?? 1;

        // 返回 JSON 响应
        return new JsonResponse([
            'success' => true,
            'data' => $body
        ], 201);
    }
}
```

### PSR-11: 容器接口

PSR-11 定义了依赖注入容器的接口。

```php
<?php
use kuiper\di\attribute\Service;
use Psr\Container\ContainerInterface;

#[Service]
class OrderService
{
    public function __construct(
        private ContainerInterface $container
    ) {}

    public function processOrder(int $orderId): void
    {
        // 从容器动态获取服务
        $paymentService = $this->container->get(PaymentServiceInterface::class);
        $notificationService = $this->container->get(NotificationServiceInterface::class);

        $paymentService->charge($orderId);
        $notificationService->notify($orderId);
    }
}
```

::: tip 推荐使用构造函数注入
虽然 PSR-11 支持从容器动态获取服务，但推荐使用构造函数注入，因为它：
- 使依赖关系更明确
- 支持类型检查
- 更易于测试
:::

### PSR-14: 事件分发

PSR-14 定义了事件分发器和监听器的接口。

```php
<?php
use kuiper\di\attribute\Service;
use Psr\EventDispatcher\EventDispatcherInterface;

#[Service]
class UserService
{
    public function __construct(
        private EventDispatcherInterface $dispatcher
    ) {}

    public function createUser(array $data): User
    {
        // 派发前置事件
        $this->dispatcher->dispatch(new UserCreatingEvent($data));

        $user = $this->repository->create($data);

        // 派发后置事件
        $this->dispatcher->dispatch(new UserCreatedEvent($user));

        return $user;
    }
}
```

### PSR-15: HTTP 中间件

PSR-15 定义了 HTTP 中间件的接口。

```php
<?php
use kuiper\di\attribute\Component;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

#[Component]
class LoggingMiddleware implements MiddlewareInterface
{
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        // 前置处理
        $startTime = microtime(true);

        // 调用下一个中间件/控制器
        $response = $handler->handle($request);

        // 后置处理
        $duration = microtime(true) - $startTime;
        $response = $response->withHeader('X-Response-Time', (string)$duration);

        return $response;
    }
}
```

### 遵循 PSR 标准的好处

1. **互操作性**：可以与其他 PSR 兼容的库无缝集成
2. **可替换性**：可以轻松更换 PSR 接口的实现
3. **标准化**：使用行业公认的接口和约定
4. **社区支持**：受益于 PHP 社区的最佳实践
5. **降低学习成本**：熟悉的接口，更容易上手

::: tip PSR 标准资源
- [PSR-3: Logger Interface](https://www.php-fig.org/psr/psr-3/)
- [PSR-6: Caching Interface](https://www.php-fig.org/psr/psr-6/)
- [PSR-11: Container Interface](https://www.php-fig.org/psr/psr-11/)
- [PSR-14: Event Dispatcher](https://www.php-fig.org/psr/psr-14/)
- [PSR-15: HTTP Handlers](https://www.php-fig.org/psr/psr-15/)
:::

## 下一步

了解了配置系统后，您可以：

- 🔄 [依赖注入](/concepts/dependency-injection.md) - 了解容器如何使用配置
- 🏷️ [属性系统](/concepts/attributes.md) - 学习如何使用属性配置组件
- 📚 [API 参考](/api/) - 查看所有可用配置选项
