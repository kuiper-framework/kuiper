# 配置系统

Kuiper 框架提供了灵活的配置系统，支持应用级配置、模块配置和环境变量配置。

::: tip 配置系统概述
Kuiper 的配置系统分为两个层面：
1. **应用配置（config.php）**：定义应用运行时配置（数据库、缓存、日志等），**所有配置必须放在 `application` 键下**
2. **容器配置（container.php）**：定义依赖注入容器行为（组件扫描、配置类）

`application.env`（环境变量 `APP_ENV`，默认 `dev`）与 `application.name`
（环境变量 `APP_NAME`，默认 `app`）由 `kuiper\runtime\Runtime` 在构建容器前自动注入，无需手写。
各模块的配置类统一读取 `application.*` 子树，顶层散写的配置不会生效。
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
| 实现 | `runtime/src/AutoConfigurationLoader.php`（runtime 包） |
| 调用 | `runtime/src/Runtime.php`（构建容器前） |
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
| **格式** | 返回配置数组（根键为 `application`） | 返回容器配置数组 |
| **环境变量** | 按约定使用 `env()` 读取 | 同为 PHP 文件可调用 `env()`，但通常不用于运行时配置 |
| **优先级** | 可由自动装配的配置类合并默认值 | 固定值 |

## 配置类型

### 应用配置

应用配置以 `application` 为根键，包含应用级别的配置项。

```php
<?php
// src/config.php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        // application.name / application.env 由运行时自动注入，
        // 分别取 APP_NAME（默认 app）与 APP_ENV（默认 dev）
        'logging' => [
            'path' => env('LOGGING_PATH', __DIR__.'/../logs'),
        ],
    ],
];
```

**常用应用配置项**：

| 配置项 | 说明 | 默认值 | 环境变量 |
|--------|------|--------|----------|
| `application.name` | 应用名称 | `app` | `APP_NAME` |
| `application.env` | 运行环境 | `dev` | `APP_ENV` |
| `application.base_path` | 项目根目录 | 入口推算的 basePath | — |

::: tip 关于 debug
`application.debug` 不是框架读取的配置键。错误详情开关请使用
`application.web.error.display`（环境变量 `WEB_ERROR_DISPLAY`），
日志级别请配置 `application.logging.loggers.root.level`。
:::

### 模块配置

各个功能模块的配置都挂在 `application` 下的模块键上，默认值由对应的 `*Configuration`
类合并（`mergeWhenAbsent`），配置文件里只需覆盖需要改动的项。

#### 日志配置

配置键：`application.logging.{path,loggers}`。`loggers` 下每个 logger 支持
`level`、`log_file`、`error_log_file`、`console`、`processors` 等字段；
`root` 是根 logger（对应应用名）。

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        'logging' => [
            'path' => env('LOGGING_PATH', __DIR__.'/../logs'),
            'loggers' => [
                'root' => [
                    'level' => env('LOGGING_LEVEL', 'info'),
                    'log_file' => env('LOGGING_LOG_FILE', 'default.log'),
                    'error_log_file' => env('LOGGING_ERROR_LOG_FILE', 'error.log'),
                ],
            ],
        ],
    ],
];
```

#### 缓存配置

配置键：`application.cache.*`。缓存是分层驱动：`memory`（内存）、`file`（文件）、
`metadata`（元数据，默认开启）、`redis`（Redis，默认 null 表示不挂载）。

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        'cache' => [
            'lifetime' => (int) env('CACHE_LIFETIME', '0'),
            'memory' => [
                'enabled' => true,
                // L1 内存层条目的最大生存期（秒），0 表示不截断（默认）；
                // 过期时间仍由池的默认 TTL（CACHE_LIFETIME）控制
                'lifetime' => (int) env('CACHE_MEMORY_LIFETIME', '0'),
                'max_items' => (int) env('CACHE_MEMORY_MAX_ITEMS', '1000'),
                'serialize' => (bool) env('CACHE_MEMORY_SERIALIZE', 'false'),
            ],
            'file' => [
                'enabled' => true,
                // 缺省目录按 uid 隔离（FileDriver::defaultDir()）：
                // sys_get_temp_dir().'/kuiper-cache-'.getmyuid()
                'dir' => env('CACHE_FILE_DIR', sys_get_temp_dir().'/kuiper-cache-'.(getmyuid() ?: 'anon')),
            ],
            'metadata' => [
                'enabled' => true,
                'dir' => env('CACHE_METADATA_FILE_DIR', sys_get_temp_dir().'/kuiper-metadata-cache-'.(getmyuid() ?: 'anon')),
            ],
            // 挂载 Redis 驱动；连接信息见 application.redis
            'redis' => [],
        ],
    ],
];
```

::: warning 注意
- 文件驱动**没有 `ttl` 选项**：条目的过期时间由 `CacheItem` 的 expiration 决定
  （池的默认 TTL 在 `getItem()` 时注入），`FileDriver` 不消费任何 ttl 配置键
  （`CACHE_FILE_TTL` / `CACHE_METADATA_FILE_TTL` 均不存在）；
- `file.enabled` / `metadata.enabled` 走对应环境变量（`CACHE_FILE_ENABLED` 缺省
  `false`、`CACHE_METADATA_ENABLED` 缺省 `true`），`memory.serialize` 对应
  `CACHE_MEMORY_SERIALIZE`；
- 文件驱动与元数据缓存的目录会做**属主与软链校验**：目录必须归当前用户所有、
  不能是符号链接，否则构造期抛 `RuntimeException`（见
  [v0.9.4 迁移说明 M36](../guide/migration-v0.9.4.md#m36)）。
:::

#### Redis 连接

配置键：`application.redis.{host,port,password,database}`，由缓存等组件共用。

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        'redis' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_PORT', '6379'),
            'password' => env('REDIS_PASSWORD'),
            'database' => (int) env('REDIS_DATABASE', '0'),
        ],
    ],
];
```

#### Web 配置

配置键：`application.web.*`，常用项：

| 配置键 | 说明 | 环境变量 |
|--------|------|----------|
| `application.web.log_file` | 访问日志文件 | `WEB_LOG_FILE` |
| `application.web.log_sample_rate` | 访问日志采样率（0.0~1.0） | `WEB_LOG_SAMPLE_RATE` |
| `application.web.log_max_body_size` | 日志记录请求体上限（字节） | `WEB_LOG_MAX_BODY_SIZE` |
| `application.web.access_log_enabled` | 是否启用访问日志 | `WEB_ACCESS_LOG_ENABLED` |
| `application.web.health_check_enabled` | 是否启用健康检查 | `WEB_HEALTH_CHECK_ENABLED` |
| `application.web.session.enabled` | 是否启用会话 | `WEB_SESSION_ENABLED` |
| `application.web.error.display` | 是否显示错误详情 | `WEB_ERROR_DISPLAY` |

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        'web' => [
            'log_sample_rate' => (float) env('WEB_LOG_SAMPLE_RATE', '1.0'),
            'session' => [
                'enabled' => true,
                'cookie_lifetime' => (int) env('WEB_SESSION_COOKIE_LIFETIME', '1800'),
            ],
        ],
    ],
];
```

::: tip 模块配置规范
模块配置统一挂在 `application.<模块名>` 下，如 `application.logging`、`application.cache`、
`application.redis`、`application.database`、`application.web`。每个模块有对应的
`*Configuration` 类负责合并默认值并注册 Bean。
:::

### 环境变量配置

使用 `env()` 函数从环境变量读取配置。函数位于 `kuiper\helper` 命名空间，需要
`use function kuiper\helper\env;`。

数据库配置的键是**扁平**的 `application.database.*`（没有 `connections` 子结构）：

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        'database' => [
            'driver' => env('DB_DRIVER', 'mysql'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => (int) env('DB_PORT', '3306'),
            'user' => env('DB_USER'),
            'password' => env('DB_PASSWORD'),
            'name' => env('DB_NAME'),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'table_prefix' => env('DB_TABLE_PREFIX'),
            'logging' => 'true' === env('DB_LOGGING'),
        ],
    ],
];
```

::: tip 环境变量命名规范
- 使用大写字母和下划线
- 使用前缀区分不同服务（如 `DB_`、`REDIS_`、`CACHE_`、`LOGGING_`）
- 提供合理的默认值
:::

## 环境变量

### 使用方式

**基本用法**：

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

$apiKey = env('API_KEY');            // 未设置时返回 null
$debug = env('APP_DEBUG', false);    // 可选，默认 false（未设置时保持原始类型）
```

**嵌套配置**：

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        'smtp' => [
            'host' => env('SMTP_HOST', 'localhost'),
            'port' => (int) env('SMTP_PORT', '587'),
            'username' => env('SMTP_USERNAME'),
            'password' => env('SMTP_PASSWORD'),
        ],
    ],
];
```

### .env 文件支持

Kuiper 通过 `symfony/runtime` 读取项目根目录的 `.env` 文件。

```bash
# .env
APP_NAME=my-app
APP_ENV=dev

# 日志（application.logging）
LOGGING_PATH=logs
LOGGING_LEVEL=info

# 数据库（application.database）
DB_DRIVER=mysql
DB_HOST=localhost
DB_PORT=3306
DB_NAME=my_app
DB_USER=root
DB_PASSWORD=secret

# Redis（application.redis）
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=
REDIS_DATABASE=0

# 缓存（application.cache）
CACHE_LIFETIME=0
CACHE_MEMORY_ENABLED=true
CACHE_FILE_ENABLED=false
```

::: tip .env 文件位置
`.env` 文件应该放在项目根目录，与 `vendor/`、`src/` 同级。不要将 `.env` 提交到版本控制系统。
`symfony/runtime` 的 `bootEnv()` 会读取 `project_dir/.env`，文件缺失会直接抛 `PathException`，
因此新项目至少要提交一份只含非敏感默认值的 `.env`（或部署时 `cp .env.example .env`）。
:::

### 环境变量替换语法

**简单替换**：

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        'database' => [
            'host' => env('DB_HOST', 'localhost'),
        ],
    ],
];
```

**类型转换**：

`env()` 未设置环境变量时返回默认值并保留其原始类型；环境变量存在时返回**字符串**，
因此数值配置需要显式转换：

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        'debug' => env('APP_DEBUG', false),             // 未设置 -> bool false；设置 -> string
        'database' => [
            'port' => (int) env('DB_PORT', '3306'),      // 显式转 int
        ],
        'http' => [
            'timeout' => (float) env('TIMEOUT', '30.0'), // 显式转 float
        ],
    ],
];
```

布尔语义推荐使用配套的 `env_bool()`（`1/true/on/yes` 为真，`0/false/off/no/空` 为假，
其它值抛异常）：

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env_bool;

return [
    'application' => [
        'web' => [
            'access_log_enabled' => env_bool('WEB_ACCESS_LOG_ENABLED', true),
        ],
    ],
];
```

**数组值**：

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        // 使用时需要自行拆分：explode(',', $config['allowed_hosts'])
        'allowed_hosts' => env('ALLOWED_HOSTS', 'localhost,127.0.0.1'),
    ],
];
```

## 配置值来源

配置值按以下方式确定：

1. **config.php 中使用 env() 函数**：配置文件是配置的主要来源
2. **env() 函数的行为**：如果环境变量存在则使用，否则使用提供的默认值
3. **Configuration 类的默认值**：框架模块提供的默认配置

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

// config.php 中定义配置
return [
    'application' => [
        // env() 函数：环境变量存在则使用，否则使用默认值 false
        'web' => [
            'error' => [
                'display' => 'true' === env('WEB_ERROR_DISPLAY'),
            ],
        ],
    ],
];

// 实际行为：
// - 有 WEB_ERROR_DISPLAY 环境变量 → 使用环境变量的值
// - 无 WEB_ERROR_DISPLAY 环境变量 → 使用默认值 false
```

::: warning 配置值的确定方式
环境变量**不是**独立于配置文件的配置来源。所有配置值都在 `config.php` 中定义，`env()` 函数是**在配置文件中**读取环境变量的方式。

```text
❌ 错误理解：环境变量会覆盖配置文件
   环境变量不会自动覆盖任何配置

✅ 正确理解：配置文件中使用 env() 来读取环境变量
   'display' => 'true' === env('WEB_ERROR_DISPLAY')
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

**方式 1: 真实环境变量**

`.env` 只服务本地开发；生产环境应由容器编排 / CI 注入真实环境变量。
Symfony Dotenv 不会覆盖已经存在的环境变量，因此同名变量以部署环境注入的为准：

```bash
# 本地 .env（不要提交含敏感值的版本）
APP_ENV=dev
DB_HOST=localhost

# 生产环境（由部署平台注入，例如 Kubernetes env）
APP_ENV=production
DB_HOST=prod.example.com
```

::: warning 不要把 .env.development 当作环境切换机制
`symfony/runtime` 的 `bootEnv()` 只加载项目根目录的 `.env`（以及可选的 `.env.local`），
不会自动加载 `.env.development` / `.env.production`。环境差异请通过部署时注入的环境变量表达。
:::

**方式 2: 条件配置**

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'root' => [
                    'level' => env('APP_ENV') === 'dev' ? 'debug' : 'info',
                ],
            ],
        ],
    ],
];
```

## 配置示例

### config.php 示例

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    // 应用基础配置
    'application' => [
        // application.name / application.env 由运行时自动注入，这里无需重复声明

        // 日志配置
        'logging' => [
            'path' => env('LOGGING_PATH', __DIR__.'/../logs'),
            'loggers' => [
                'root' => [
                    'level' => env('LOGGING_LEVEL', 'info'),
                ],
            ],
        ],

        // 缓存配置
        'cache' => [
            'lifetime' => (int) env('CACHE_LIFETIME', '0'),
            'file' => [
                'enabled' => true,
                // 缺省目录按 uid 隔离（sys_get_temp_dir().'/kuiper-cache-'.getmyuid()）；
                // 目录会做属主与软链校验，指向共享存储请用 Redis 驱动
                'dir' => sys_get_temp_dir().'/kuiper-cache-'.(getmyuid() ?: 'anon'),
            ],
            // 挂载 Redis 驱动（连接信息见 application.redis）
            'redis' => [],
        ],

        // Redis 连接
        'redis' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_PORT', '6379'),
            'password' => env('REDIS_PASSWORD'),
            'database' => (int) env('REDIS_DATABASE', '0'),
        ],

        // 数据库配置（扁平结构，没有 connections 子键）
        'database' => [
            'driver' => env('DB_DRIVER', 'mysql'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => (int) env('DB_PORT', '3306'),
            'user' => env('DB_USER'),
            'password' => env('DB_PASSWORD'),
            'name' => env('DB_NAME'),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'table_prefix' => env('DB_TABLE_PREFIX'),
        ],

        // Web 配置
        'web' => [
            'log_sample_rate' => (float) env('WEB_LOG_SAMPLE_RATE', '1.0'),
            'session' => [
                'enabled' => 'true' === env('WEB_SESSION_ENABLED'),
            ],
        ],
    ],
];
```

### container.php 示例

```php
<?php
declare(strict_types=1);

use App\attributes\AppConfiguration;

return [
    // 组件扫描：自动发现带 #[Component] / #[Service] / #[Configuration] 的类
    'component_scan' => [
        'App\\controller',
        'App\\service',
        'App\\repository',
        'App\\attributes',
    ],

    // 可选：应用自身的配置类。框架内置配置类（WebConfiguration、
    // LoggerConfiguration、CacheConfiguration 等）由自动装配清单加载，
    // 无需在此列出；只有需要覆盖默认实现或调整顺序时才显式声明。
    'configuration' => [
        AppConfiguration::class,
    ],
];
```

::: tip 接口绑定
`container.php` 没有 `interfaces` 键。接口到实现的绑定方式是：在实现类上标注
`#[Component]` / `#[Service]`，组件扫描会自动把实现类以类名和其实现的接口名注册到容器，
构造函数按接口类型即可注入（详见 [依赖注入](/concepts/dependency-injection.md)）。
:::

### 读取配置的代码

```php
<?php
declare(strict_types=1);

namespace App\service;

use kuiper\di\attribute\Service;
use kuiper\helper\ConfigInterface;
use PDO;

#[Service]
class DatabaseService
{
    public function __construct(
        private ConfigInterface $config
    ) {}

    public function getConnection(): PDO
    {
        $host = $this->config->getString('application.database.host', 'localhost');
        $port = $this->config->getInt('application.database.port', 3306);
        $name = $this->config->getString('application.database.name');
        $user = $this->config->getString('application.database.user');
        $password = $this->config->getString('application.database.password');

        return new PDO(
            "mysql:host={$host};port={$port};dbname={$name}",
            $user,
            $password
        );
    }
}
```

::: tip 配置读取方式
- 通过注入 `kuiper\helper\ConfigInterface` 访问配置
- 使用点号分隔的路径访问嵌套配置，键都带 `application.` 前缀
- `get()` 返回 `mixed`；需要具体类型时用 `getString()`、`getInt()`、`getFloat()`、`getBool()`
- 可以用 `has()` 判断配置项是否存在
:::

### 运行时读取与更新配置

`application.*` 配置在容器构建时被各 `*Configuration` 类读取并用于创建单例 Bean。
容器构建完成后，`ConfigInterface::set()` 只会改变配置对象本身，**不会重建已经创建的单例**：

```php
<?php
declare(strict_types=1);

namespace App\service;

use kuiper\di\attribute\Service;
use kuiper\helper\ConfigInterface;

#[Service]
class FeatureFlagService
{
    public function __construct(
        private ConfigInterface $config
    ) {}

    public function isEnabled(string $flag): bool
    {
        // 每次都从配置对象读取，因此 set() 后立刻可见
        return $this->config->getBool('application.features.'.$flag);
    }

    public function enable(string $flag): void
    {
        $this->config->set('application.features.'.$flag, true);
    }
}
```

::: warning 运行时更新配置的限制
- 只影响之后的 `ConfigInterface` 读取；已构建的 Bean（数据库连接、日志器、缓存池等）不会因 `set()` 重新初始化
- 需要动态变化的业务流程，请把配置读取放在方法内部（如上例），而不是构造时缓存
- 进程级缓存（`application.cache.*`、`application.logging.*`）应在启动前确定
:::

## 最佳实践

### 配置分离

**原则**：将不同类型的配置分离到不同的文件或区域。

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        // 应用配置
        'name' => env('APP_NAME', 'my-app'),

        // 日志配置（application.logging）
        'logging' => [
            'path' => env('LOGGING_PATH', 'logs'),
        ],

        // 缓存配置（application.cache）
        'cache' => [
            'lifetime' => (int) env('CACHE_LIFETIME', '0'),
        ],

        // 数据库配置（application.database）
        'database' => [
            'host' => env('DB_HOST', 'localhost'),
        ],
    ],
];
```

### 敏感信息处理

**原则**：永远不要在配置文件中硬编码敏感信息。

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

// ❌ 错误：硬编码密码
$bad = [
    'application' => [
        'database' => [
            'password' => 'my_secret_password',  // 不要这样做！
        ],
    ],
];

// ✅ 正确：使用环境变量
$good = [
    'application' => [
        'database' => [
            'password' => env('DB_PASSWORD'),
        ],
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
declare(strict_types=1);

namespace App\attributes;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;
use kuiper\helper\ConfigInterface;
use PDO;

#[Configuration]
class DatabaseConfiguration
{
    #[Bean]
    public function connection(ConfigInterface $config): PDO
    {
        $host = $config->getString('application.database.host');
        $name = $config->getString('application.database.name');

        // 验证必需配置
        if ('' === $host) {
            throw new \InvalidArgumentException('application.database.host is required');
        }

        if ('' === $name) {
            throw new \InvalidArgumentException('application.database.name is required');
        }

        return new PDO("mysql:host={$host};dbname={$name}");
    }
}
```

### 配置文档化

**原则**：为所有配置项提供清晰的文档。

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        /**
         * 缓存配置（application.cache）
         *
         * - lifetime: 缓存项默认生命周期（秒），0 表示不过期
         * - memory: 内存层（enabled/lifetime/max_items/serialize）
         * - file: 文件层（enabled/dir；无 ttl 选项，过期由池的默认 TTL 控制）
         * - metadata: 元数据层（enabled/dir）
         * - redis: Redis 层，[] 表示启用，null 表示不挂载；连接信息见 application.redis
         */
        'cache' => [
            'lifetime' => (int) env('CACHE_LIFETIME', '0'),
            'file' => [
                'enabled' => true,
                'dir' => sys_get_temp_dir().'/kuiper-cache-'.(getmyuid() ?: 'anon'),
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
APP_ENV=dev
LOGGING_PATH=logs
LOGGING_LEVEL=info

# 数据库（application.database）
DB_DRIVER=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=my_app
DB_USER=root
DB_PASSWORD=secret

# Redis（application.redis）
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=
REDIS_DATABASE=0

# 缓存（application.cache）
CACHE_LIFETIME=0
CACHE_MEMORY_ENABLED=true
CACHE_FILE_ENABLED=false
CACHE_REDIS_ENABLED=false
```

### config.php 文件

```php
<?php
declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        // application.name / application.env 由运行时自动注入，无需手写

        'logging' => [
            'path' => env('LOGGING_PATH', __DIR__.'/../logs'),
            'loggers' => [
                'root' => [
                    'level' => env('LOGGING_LEVEL', 'info'),
                ],
            ],
        ],

        'database' => [
            'driver' => env('DB_DRIVER', 'mysql'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => (int) env('DB_PORT', '3306'),
            'user' => env('DB_USER'),
            'password' => env('DB_PASSWORD'),
            'name' => env('DB_NAME'),
        ],

        'redis' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_PORT', '6379'),
            'password' => env('REDIS_PASSWORD'),
            'database' => (int) env('REDIS_DATABASE', '0'),
        ],

        'cache' => [
            'lifetime' => (int) env('CACHE_LIFETIME', '0'),
            'memory' => [
                // 框架缺省为「不启用」（CACHE_MEMORY_ENABLED 未设置即 false），
                // 这里显式跟随环境变量，是否开启由 .env 决定
                'enabled' => 'true' === env('CACHE_MEMORY_ENABLED'),
            ],
            // 挂载 Redis 驱动需要 CACHE_REDIS_ENABLED=true（或显式写 enabled=true；
            // 显式 enabled=false 优先于环境变量，可强制关闭）
            'redis' => null,
        ],
    ],
];
```

### container.php 文件

```php
<?php
declare(strict_types=1);

use App\attributes\AppConfiguration;

return [
    'component_scan' => [
        'App\\controller',
        'App\\service',
        'App\\repository',
    ],

    // 框架内置配置类由自动装配加载，这里只声明应用自己的配置类
    'configuration' => [
        AppConfiguration::class,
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
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\PostMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class UserController extends AbstractController
{
    use ControllerTrait;

    // 动作方法不能注入 ServerRequestInterface 参数；用 $this->getRequest() 取请求
    #[PostMapping("/users")]
    public function store(): ResponseInterface
    {
        $request = $this->getRequest();

        // 解析请求体
        $body = $request->getParsedBody();

        // 获取请求头
        $contentType = $request->getHeaderLine('Content-Type');

        // 获取查询参数
        $page = $request->getQueryParams()['page'] ?? 1;

        // 返回 JSON 响应（框架没有 JsonResponse 类）
        return $this->json([
            'success' => true,
            'content_type' => $contentType,
            'page' => $page,
            'data' => $body,
        ]);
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
