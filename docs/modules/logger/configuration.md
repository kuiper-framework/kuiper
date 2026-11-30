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

use kuiper\helper\env;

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
                    'file' => 'database.log',
                ],

                // API 访问日志器
                'api' => [
                    'level' => 'info',
                    'file' => 'api.log',
                ],

                // 性能分析日志器
                'performance' => [
                    'level' => 'debug',
                    'file' => 'performance.log',
                ],
            ],
        ],
    ],
];
```

### 使用特定日志器

有两种方式将类分配到特定日志器：

#### 方式 1: 通过 logger 配置

```php
'logger' => [
    // 将数据库相关的类分配到 database 日志器
    'App\\Service\\Database\\' => 'database',

    // 将 API 控制器分配到 api 日志器
    'App\\Controller\\Api\\' => 'api',

    // 将性能追踪服务分配到 performance 日志器
    'App\\Service\\Performance\\' => 'performance',
],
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
```

### 配置继承规则

配置按命名空间层次继承，具体规则如下：

1. 从最具体的匹配开始查找
2. 如果没有找到，向上查找父命名空间
3. 最后使用根日志器的配置

**示例：**

对于类 `App\Service\Database\UserRepository`：

```php
'level' => [
    'App\\' => 'info',                          // 第 4 选择
    'App\\Service\\' => 'debug',                // 第 3 选择
    'App\\Service\\Database\\' => 'notice',     // 第 1 选择 ✓
    'App\\Service\\Cache\\' => 'warning',
],
```

查找顺序：
1. `App\Service\Database\` → 找到，使用 `notice`
2. 如果没找到，查找 `App\Service\` → 使用 `debug`
3. 如果还没找到，查找 `App\` → 使用 `info`
4. 最后使用根日志器配置

### 日志器分配层次配置

```php
'logger' => [
    // 将整个 Service 命名空间分配到 database 日志器
    'App\\Service\\' => 'database',

    // API 子命名空间覆盖为 api 日志器
    'App\\Service\\Api\\' => 'api',

    // Cache 子命名空间覆盖为 cache 日志器
    'App\\Service\\Cache\\' => 'cache',
],
```

对于类 `App\Service\Api\UserService`：
1. 首先匹配 `App\Service\Api\` → 使用 `api` 日志器
2. 如果没找到，匹配 `App\Service\` → 使用 `database` 日志器
3. 最后使用根日志器

## 完整配置示例

### 生产环境配置

```php
<?php

declare(strict_types=1);

use kuiper\helper\env;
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
                    'file' => 'database.log',
                ],

                // API 访问日志
                'api' => [
                    'level' => 'info',
                    'file' => 'api.log',
                ],
            ],

            // 细粒度的日志级别控制
            'level' => [
                // 第三方库减少日志输出
                'GuzzleHttp\\' => 'error',
                'Monolog\\' => 'error',

                // 应用日志
                'App\\' => 'info',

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

use kuiper\helper\env;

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

如果配置无效，会抛出 `InvalidArgumentException`：

```php
// 路径遍历攻击
'log_file' => '../../etc/passwd'
// 抛出: Invalid log file path: '../../etc/passwd'. Path traversal is not allowed

// 无效的日志级别
'level' => 'invalid'
// 抛出: Invalid log level 'invalid'

// 不存在的日志器
'logger' => [
    'App\\' => 'nonexistent',
]
// 抛出: Invalid log name 'nonexistent'
```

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

确保在协程环境中使用 `CoroutineIdProcessor`：

```php
'processors' => \kuiper\swoole\coroutine\Coroutine::isEnabled()
    ? [\kuiper\logger\processor\CoroutineIdProcessor::class]
    : [\Monolog\Processor\ProcessIdProcessor::class],
```

## 下一步

- 了解如何使用 [处理器和格式化器](handlers-formatters.md)
- 学习如何使用 [日志处理器](processors.md) 增强日志数据
- 查看 [测试指南](testing.md) 了解日志测试方法
