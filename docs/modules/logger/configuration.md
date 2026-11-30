# 日志配置指南

本文档详细介绍 Kuiper 框架日志系统的配置方法，包括环境变量、配置文件、配置类等多种配置方式。

## 配置概述

Kuiper 日志系统支持三层配置结构：

1. **环境变量**: 快速配置基本参数
2. **配置文件**: 在 `src/config.php` 中配置日志选项
3. **配置类**: 使用 `@Configuration` 类进行高级配置

## 环境变量配置

### 可用的环境变量

| 环境变量 | 说明 | 默认值 |
|---------|------|--------|
| `LOGGING_PATH` | 日志文件存储目录 | `{项目根目录}/logs` |
| `LOGGING_LEVEL` | 默认日志级别 | `info` |
| `LOGGING_CONSOLE` | 是否输出到控制台 | `false` |
| `LOGGING_LOG_FILE` | 普通日志文件名 | `default.log` |
| `LOGGING_ERROR_LOG_FILE` | 错误日志文件名 | `error.log` |

### 环境变量使用示例

在 `.env` 文件中配置：

```bash
# 开发环境
LOGGING_PATH=/var/log/myapp
LOGGING_LEVEL=debug
LOGGING_CONSOLE=true

# 生产环境
LOGGING_PATH=/var/log/myapp
LOGGING_LEVEL=warning
LOGGING_CONSOLE=false
LOGGING_LOG_FILE=app.log
LOGGING_ERROR_LOG_FILE=error.log
```

## 配置文件结构

在 `src/config.php` 中，日志配置位于 `application.logging` 键下：

```php
<?php

declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        'logging' => [
            // 日志文件存储目录
            'path' => env('LOGGING_PATH', __DIR__.'/../logs'),

            // 日志器配置
            'loggers' => [
                'root' => [
                    // 是否输出到控制台
                    'console' => env('LOGGING_CONSOLE', false),

                    // 日志级别
                    'level' => env('LOGGING_LEVEL', 'info'),

                    // 普通日志文件
                    'log_file' => env('LOGGING_LOG_FILE', 'app.log'),

                    // 错误日志文件
                    'error_log_file' => env('LOGGING_ERROR_LOG_FILE', 'error.log'),

                    // 日志处理器
                    'processors' => [
                        // 自动选择进程 ID 或协程 ID 处理器
                        \kuiper\swoole\coroutine\Coroutine::isEnabled()
                            ? \kuiper\logger\processor\CoroutineIdProcessor::class
                            : \Monolog\Processor\ProcessIdProcessor::class,
                    ],
                ],
            ],

            // 基于命名空间的日志级别配置
            'level' => [
                // 配置示例见下文
            ],

            // 将特定类分配到特定日志器
            'logger' => [
                // 配置示例见下文
            ],
        ],
    ],
];
```

::: warning root 日志器只支持以上 5 个键
`loggers.root` 只会读取 `level`、`console`、`log_file`、`error_log_file`、`processors`，**其他键（包括 `handlers`）会被框架完全忽略**——root 日志器的 handlers 由框架根据上述键自动构造（stderr 控制台、`path` 下的普通/错误日志文件）。

需要自定义 Monolog Handler 时，必须定义一个具名（非根）日志器并在其上配置 `handlers`，再通过 `logger` 配置或 `LoggerFactory::create(类名)` 使用它。详见 [处理器和格式化器](handlers-formatters.md)。
:::

**root 配置键一览：**

| 键 | 类型 | 说明 | 对应环境变量 |
|----|------|------|-------------|
| `level` | string | 日志级别（debug/info/notice/warning/error/critical/alert/emergency） | `LOGGING_LEVEL` |
| `console` | bool | 是否输出到 stderr | `LOGGING_CONSOLE` |
| `log_file` | string | 普通日志文件名（相对 `path`，不能是绝对路径或含 `..`） | `LOGGING_LOG_FILE` |
| `error_log_file` | string | 错误日志文件名（固定以 ERROR 级别写入） | `LOGGING_ERROR_LOG_FILE` |
| `processors` | array | 日志处理器类名数组 | 无 |

`log_file` / `error_log_file` 生效的前提是配置了 `path`；未配置 `path` 时只会写控制台（如 `console` 开启）。

## LoggerConfiguration 类

`LoggerConfiguration` 是日志系统的核心配置类，负责：

- 创建和配置 `LoggerFactory`
- 验证日志文件路径
- 设置日志处理器和格式化器
- 防止路径遍历攻击

### 核心方法

#### validateLogPath()

验证日志文件路径的安全性，防止路径遍历攻击：

```php
protected function validateLogPath(string $basePath, string $logFile): string
```

**安全检查：**
- 拒绝空文件名
- 拒绝绝对路径
- 拒绝包含 `..` 的路径
- 确保路径在基础目录内
- 自动创建不存在的目录

#### createRootLogger()

创建根日志器配置：

```php
protected function createRootLogger(string $name, array $config): array
```

返回包含处理器和格式化器的配置数组。

#### createStreamHandler()

创建流处理器配置：

```php
protected function createStreamHandler(string $stream, Level $level): array
```

## 多日志器配置

Kuiper 支持配置多个日志器，每个日志器可以独立配置输出目标、日志级别和处理器。

### 配置多个日志器

```php
<?php

declare(strict_types=1);

return [
    'application' => [
        'logging' => [
            'path' => __DIR__.'/../logs',

            'loggers' => [
                // 根日志器（默认）
                'root' => [
                    'console' => true,
                    'level' => 'info',
                    'log_file' => 'app.log',
                    'error_log_file' => 'error.log',
                ],

                // 数据库专用日志器
                'database' => [
                    'level' => 'debug',
                    // 注意：非根日志器的 file 不会拼接 logging.path，
                    // 必须写完整路径（相对路径会落到进程工作目录）
                    'file' => __DIR__.'/../logs/database.log',
                ],

                // API 访问日志器
                'api' => [
                    'level' => 'info',
                    'file' => __DIR__.'/../logs/api.log',
                ],

                // 性能分析日志器
                'performance' => [
                    'level' => 'debug',
                    'file' => __DIR__.'/../logs/performance.log',
                ],
            ],
        ],
    ],
];
```

::: tip 非根日志器的 file 是完整路径
与 root 的 `log_file`（自动拼接到 `path` 下）不同，具名日志器的 `file` 会原样传给 Monolog 的文件处理器，**不会**拼接 `logging.path`。请写完整（绝对）路径；写相对路径时文件会落在进程当前工作目录（CWD）下。
:::

### 使用特定日志器

有两种方式将类分配到特定日志器：

#### 方式 1: 通过 logger 配置

```php
<?php

declare(strict_types=1);

return [
    'application' => [
        'logging' => [
            'logger' => [
                // 将数据库相关的类分配到 database 日志器
                'App\\Service\\Database\\' => 'database',

                // 将 API 控制器分配到 api 日志器
                'App\\Controller\\Api\\' => 'api',

                // 将性能追踪服务分配到 performance 日志器
                'App\\Service\\Performance\\' => 'performance',
            ],
        ],
    ],
];
```

#### 方式 2: 通过日志器工厂

```php
<?php

declare(strict_types=1);

namespace App\Service\Database;

use kuiper\logger\LoggerFactoryInterface;
use Psr\Log\LoggerInterface;

class ConnectionService
{
    private readonly LoggerInterface $logger;

    public function __construct(LoggerFactoryInterface $loggerFactory)
    {
        // 通过类名获取对应的日志器
        $this->logger = $loggerFactory->create(self::class);
    }

    public function connect(): void
    {
        $this->logger->info('Connecting to database');
        // 将使用 database 日志器
    }
}
```

## 层次化配置

Kuiper 支持基于命名空间的层次化日志配置，实现细粒度的日志级别控制。

### 日志级别层次配置

```php
<?php

declare(strict_types=1);

return [
    'application' => [
        'logging' => [
            'level' => [
                // 为整个 App 命名空间设置 info 级别
                'App\\' => 'info',

                // Service 子命名空间使用 debug 级别
                'App\\Service\\' => 'debug',

                // Database 子命名空间使用 notice 级别（更严格的过滤）
                'App\\Service\\Database\\' => 'notice',

                // Controller 命名空间使用 warning 级别
                'App\\Controller\\' => 'warning',
            ],
        ],
    ],
];
```

### 配置继承规则

框架会把 `level` / `logger` 中的扁平键（如 `'App\\Service\\'`）展开成按 `\` 分段的嵌套表，查找时**沿类的命名空间逐段下钻**，并在下钻到的最深节点上取值：

1. 从命名空间第一段开始，逐段向下查找嵌套表
2. 遇到不存在的段就停止，取当前节点上的值
3. **不会向上回溯**——如果停下的节点本身没有值（即没有以该前缀结尾的配置键），直接回退到根日志器

**示例：**

对于类 `App\Service\Database\UserRepository`：

```php
return [
    'level' => [
        'App\\' => 'info',
        'App\\Service\\' => 'debug',
        'App\\Service\\Database\\' => 'notice',     // ← 命中这个（下钻最深且该节点有值）
        'App\\Service\\Cache\\' => 'warning',
    ],
];
```

类 `App\Service\Database\UserRepository` 依次下钻 `App` → `Service` → `Database`，停在 `Database` 节点，该节点有值 `notice`，于是使用 `notice`。

::: warning 不向上回溯：中间前缀必须显式配置
下钻停止的节点必须有值，否则上层配置不会生效。例如同时只配置这两项：

```php
return [
    'level' => [
        'App\\' => 'info',
        'App\\Service\\Cache\\' => 'warning',
    ],
];
```

- `App\Service\Cache\Store` → 下钻 `App` → `Service` → `Cache`，命中 `warning`
- `App\Service\Foo` → 下钻 `App` → `Service` 后停止（`Foo` 不存在），而 `Service` 节点自身没有值 → **`App\` 的 `info` 被跳过，直接回退到根日志器级别**

因此，想让 `App\` 覆盖 `App` 下所有类，请把中间前缀也补上：

```php
return [
    'level' => [
        'App\\' => 'info',
        'App\\Service\\' => 'info',                 // 补上中间前缀
        'App\\Service\\Cache\\' => 'warning',
    ],
];
```
:::

### 日志器分配层次配置

```php
<?php

declare(strict_types=1);

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'root' => ['level' => 'info'],
                'database' => ['file' => __DIR__.'/../logs/database.log'],
                'api' => ['file' => __DIR__.'/../logs/api.log'],
                'cache' => ['file' => __DIR__.'/../logs/cache.log'],
            ],

            'logger' => [
                // 将整个 Service 命名空间分配到 database 日志器
                'App\\Service\\' => 'database',

                // API 子命名空间覆盖为 api 日志器
                'App\\Service\\Api\\' => 'api',

                // Cache 子命名空间覆盖为 cache 日志器
                'App\\Service\\Cache\\' => 'cache',
            ],
        ],
    ],
];
```

对于类 `App\Service\Api\UserService`：
1. 下钻 `App` → `Service` → `Api`，`Api` 节点有值 → 使用 `api` 日志器
2. 若 `App\Service\` 未配置，下钻到 `Service` 节点后该节点无值，就会直接回退到根日志器（不会回头使用 `App\` 的配置，规则与上面的 `level` 完全一致）

> 日志器名称必须真实存在：`logger` 中引用的每个名字都必须在 `loggers` 下定义，否则启动时抛出 `Invalid log name '...'`。

## 完整配置示例

### 生产环境配置

```php
<?php

declare(strict_types=1);

use function kuiper\helper\env;
use kuiper\logger\processor\CoroutineIdProcessor;
use kuiper\swoole\coroutine\Coroutine;
use Monolog\Processor\ProcessIdProcessor;

return [
    'application' => [
        'logging' => [
            // 日志存储目录
            'path' => env('LOGGING_PATH', '/var/log/myapp'),

            'loggers' => [
                'root' => [
                    // 生产环境不输出到控制台
                    'console' => false,

                    // 使用 warning 级别减少日志量
                    'level' => 'warning',

                    // 普通日志
                    'log_file' => 'app.log',

                    // 错误日志单独存储
                    'error_log_file' => 'error.log',

                    // 根据环境选择处理器
                    'processors' => Coroutine::isEnabled()
                        ? [CoroutineIdProcessor::class]
                        : [ProcessIdProcessor::class],
                ],

                // 数据库日志（用于 SQL 调试）
                'database' => [
                    'level' => 'notice',
                    // 非根日志器的 file 写完整路径，不会拼接 logging.path
                    'file' => '/var/log/myapp/database.log',
                ],

                // API 访问日志
                'api' => [
                    'level' => 'info',
                    'file' => '/var/log/myapp/api.log',
                ],

                // 支付日志（logger 配置中引用的名字必须在这里定义）
                'payment' => [
                    'level' => 'notice',
                    'file' => '/var/log/myapp/payment.log',
                ],
            ],

            // 细粒度的日志级别控制
            'level' => [
                // 第三方库减少日志输出
                'GuzzleHttp\\' => 'error',
                'Monolog\\' => 'error',

                // 应用日志（中间前缀也要显式配置，见上文"配置继承规则"）
                'App\\' => 'info',
                'App\\Service\\' => 'info',

                // 核心业务需要详细日志
                'App\\Service\\Payment\\' => 'notice',

                // 调试困难的模块
                'App\\Service\\Integration\\' => 'debug',
            ],

            // 日志器分配
            'logger' => [
                'App\\Service\\Database\\' => 'database',
                'App\\Controller\\Api\\' => 'api',
                'App\\Service\\Payment\\' => 'payment',
            ],
        ],
    ],
];
```

### 开发环境配置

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
                    // 开发环境输出到控制台
                    'console' => true,

                    // 使用 debug 级别查看详细信息
                    'level' => 'debug',

                    'log_file' => 'dev.log',
                    'error_log_file' => 'error.log',
                ],
            ],

            'level' => [
                // 开发环境所有模块都使用 debug 级别
                'App\\' => 'debug',
            ],
        ],
    ],
];
```

## 配置验证

Kuiper 会在启动时验证日志配置：

### 路径验证

- 检查日志文件名是否为空
- 拒绝绝对路径
- 拒绝包含 `..` 的路径
- 确保路径在基础目录内
- 自动创建不存在的目录

### 配置异常

不同位置的配置错误会抛出不同的异常：

```php
<?php

declare(strict_types=1);

// 1) root 日志器配置了非法级别
$config = ['loggers' => ['root' => ['level' => 'invalid']]];
// 抛出 \UnhandledMatchError: Unhandled log level "invalid"
// 注意：这是 Error 而不是 InvalidArgumentException，catch 时要留意

// 2) 具名（非根）日志器配置了非法级别
$config = ['loggers' => ['database' => ['level' => 'invalid']]];
// 抛出 \InvalidArgumentException:
//   Invalid logger config for 'database': Invalid log level 'INVALID'
// 级别名会被转成大写

// 3) root 的 log_file 包含路径遍历
$config = ['loggers' => ['root' => ['log_file' => '../../etc/passwd']]];
// 抛出 \InvalidArgumentException:
//   Invalid log file path: '../../etc/passwd'. Path traversal is not allowed

// 4) 引用了不存在的日志器
$config = ['logger' => ['App\\' => 'nonexistent']];
// 抛出 \InvalidArgumentException:
//   Invalid log name 'nonexistent' for 'App\.__root'
```

::: warning root 级别错误是 Error，不是 Exception
`loggers.root.level` 由 `Level::fromName()` 解析，非法值会抛出 `\UnhandledMatchError`（继承自 `\Error`），无法被 `catch (\InvalidArgumentException $e)` 捕获。编写容错代码时请使用 `catch (\Throwable $e)`。
:::

## 常见问题

### 日志文件未创建

1. 检查目录权限：
   ```bash
   ls -la logs/
   chmod 755 logs/
   ```

2. 检查配置路径：
   ```php
   var_dump($config['application']['logging']['path']);
   ```

3. 查看异常信息：
   ```php
   try {
       $logger = $loggerFactory->create();
   } catch (\InvalidArgumentException $e) {
       echo $e->getMessage();
   }
   ```

### 日志级别不生效

1. 确保使用完整的命名空间：
   ```php
   $logger = $loggerFactory->create('App\\Service\\MyService');
   ```

2. 检查配置的命名空间与实际类名是否匹配：
   ```php
   // 如果类是 App\Service\User\Service
   // 配置应该是 'App\\Service\\User\\' 而不是 'App\\Service\\'
   ```

### 协程 ID 不显示

确保在协程环境中使用 `CoroutineIdProcessor`（root 日志器支持 `processors`）：

```php
<?php

declare(strict_types=1);

use kuiper\logger\processor\CoroutineIdProcessor;
use kuiper\swoole\coroutine\Coroutine;
use Monolog\Processor\ProcessIdProcessor;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'root' => [
                    'processors' => Coroutine::isEnabled()
                        ? [CoroutineIdProcessor::class]
                        : [ProcessIdProcessor::class],
                ],
            ],
        ],
    ],
];
```

## 下一步

- 了解如何使用 [处理器和格式化器](handlers-formatters.md)
- 学习如何使用 [日志处理器](processors.md) 增强日志数据
- 查看 [测试指南](testing.md) 了解日志测试方法
