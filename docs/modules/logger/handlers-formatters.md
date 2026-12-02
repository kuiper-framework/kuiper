# 处理器和格式化器

本文档介绍 Kuiper 日志系统中 Monolog 处理器（Handlers）和格式化器（Formatters）的使用方法。

## 概述

在 Monolog 中，日志记录的处理流程如下：

```text
日志记录 → 处理器 (Handler) → 格式化器 (Formatter) → 输出目标
```

- **处理器（Handler）**: 决定日志记录输出到哪里（文件、数据库、API 等）
- **格式化器（Formatter）**: 决定日志记录的最终格式（文本、JSON、HTML 等）

:::: warning root 日志器不支持 handlers 配置
`loggers.root` 只支持以下 5 个键，其余键（包括 `handlers`）会被框架**完全忽略**：

| 键 | 说明 |
|----|------|
| `level` | 日志级别，对应环境变量 `LOGGING_LEVEL` |
| `console` | 是否输出到 stderr，对应 `LOGGING_CONSOLE` |
| `log_file` | 普通日志文件名（相对 `logging.path`） |
| `error_log_file` | 错误日志文件名（相对 `logging.path`，固定 ERROR 级别） |
| `processors` | 日志处理器类名数组 |

root 的 handlers 由框架根据上述键自动构造，无法替换或追加 Monolog Handler。**需要自定义 Handler / Formatter 时，必须定义一个具名（非根）日志器**（如 `loggers.app`），在其上配置 `handlers`，再让代码使用它：

```php
return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'level' => 'info',
                    'handlers' => [
                        // ... 自定义 handler，见下文示例
                    ],
                ],
            ],

            // 方式一：把类分配到 app 日志器（按命名空间）
            'logger' => [
                'App\\' => 'app',
            ],
        ],
    ],
];
```

方式二：在代码中通过工厂获取：`$loggerFactory->create(SomeClass::class)`，命名空间命中 `'App\\' => 'app'` 时即使用 app 日志器。

::: tip 非根日志器可用键
具名日志器支持：`level`、`console`、`file`（**完整路径**，不会拼接 `logging.path`）、`rotate`（按日期轮转）、`handlers`、`processors`、`name`。
:::
::::

## Monolog 处理器

### 处理器概述

处理器负责将日志记录发送到特定的目标。每个日志器可以有多个处理器，日志记录会按顺序发送给每个处理器。

Kuiper 内置支持以下常用处理器：

| 处理器 | 说明 | 使用场景 |
|--------|------|----------|
| `StreamHandler` | 输出到流（文件、STDERR 等） | 最常用的处理器 |
| `RotatingFileHandler` | 轮转文件处理器 | 需要按日期分割日志文件 |
| `SyslogHandler` | 输出到系统日志 | 与系统集成 |
| `NullHandler` | 丢弃所有日志 | 测试或禁用日志 |
| `BufferHandler` | 缓冲日志记录 | 批量处理或条件性日志 |
| `FilterHandler` | 根据级别过滤 | 细粒度的日志控制 |
| `FingersCrossedHandler` | 积累日志直到触发级别 | 错误发生时才记录所有日志 |

### StreamHandler

流处理器是最基础的处理器，将日志记录写入任何 PHP 流（文件、URL、STDERR 等）。

#### 基本配置

root 日志器通过 `console`、`log_file`、`error_log_file` 控制输出（框架内部使用 `StreamHandler` + `LineFormatter` 实现）：

```php
<?php

declare(strict_types=1);

return [
    'application' => [
        'logging' => [
            'path' => __DIR__.'/../logs',

            'loggers' => [
                'root' => [
                    'level' => 'info',
                    'console' => true,
                    'log_file' => 'app.log',
                    'error_log_file' => 'error.log',
                ],
            ],
        ],
    ],
];
```

如需在 StreamHandler 上自定义级别或格式，请定义具名日志器并在其上配置 `handlers`：

```php
<?php

declare(strict_types=1);

use Monolog\Handler\StreamHandler;
use Monolog\Level;

return [
    'application' => [
        'logging' => [
            'path' => __DIR__.'/../logs',

            'loggers' => [
                // 具名日志器：handlers 在这里才生效
                'app' => [
                    'level' => 'info',
                    'handlers' => [
                        [
                            'handler' => [
                                'class' => StreamHandler::class,
                                'constructor' => [
                                    'stream' => __DIR__.'/../logs/app.log',
                                    'level' => Level::Info,
                                ],
                            ],
                        ],
                    ],
                ],
            ],

            // 把 App\ 命名空间下的类交给 app 日志器
            'logger' => [
                'App\\' => 'app',
            ],
        ],
    ],
];
```

#### 输出到控制台

root 日志器输出到控制台（stderr）直接使用 `console` 键：

```php
<?php

declare(strict_types=1);

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'root' => [
                    'console' => true,
                ],
            ],
        ],
    ],
];
```

具名日志器则可以用 `php://stderr` 的 StreamHandler：

```php
<?php

declare(strict_types=1);

use Monolog\Handler\StreamHandler;
use Monolog\Level;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'handlers' => [
                        [
                            'handler' => [
                                'class' => StreamHandler::class,
                                'constructor' => [
                                    'stream' => 'php://stderr',
                                    'level' => Level::Debug,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
];
```

#### 多个流处理器

在具名日志器上可以挂多个 handler：

```php
<?php

declare(strict_types=1);

use Monolog\Handler\StreamHandler;
use Monolog\Level;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'handlers' => [
                        // 所有级别的日志写入 app.log
                        [
                            'handler' => [
                                'class' => StreamHandler::class,
                                'constructor' => [
                                    'stream' => __DIR__.'/../logs/app.log',
                                    'level' => Level::Info,
                                ],
                            ],
                        ],
                        // 错误级别及以上的日志写入 error.log
                        [
                            'handler' => [
                                'class' => StreamHandler::class,
                                'constructor' => [
                                    'stream' => __DIR__.'/../logs/error.log',
                                    'level' => Level::Error,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
];
```

### RotatingFileHandler

轮转文件处理器会自动按日期分割日志文件，并自动清理旧文件。

#### 基本配置

在 `src/config.php` 的具名日志器上配置 RotatingFileHandler：

```php
<?php

declare(strict_types=1);

use Monolog\Handler\RotatingFileHandler;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'level' => 'info',
                    'handlers' => [
                        [
                            'handler' => [
                                'class' => RotatingFileHandler::class,
                                'constructor' => [
                                    'filename' => __DIR__.'/../logs/app.log',
                                    'maxFiles' => 30,  // 保留 30 天的日志
                                ],
                            ],
                        ],
                    ],
                ],
            ],

            // 让 App\ 下的类使用 app 日志器
            'logger' => [
                'App\\' => 'app',
            ],
        ],
    ],
];
```

::: tip 内置的轮转配置
具名日志器也可以不写 `handlers`，直接用 `file` + `rotate` 两个键达到同样效果（`rotate` 为保留天数）：

```php
return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'level' => 'info',
                    'file' => __DIR__.'/../logs/app.log',
                    'rotate' => 30,
                ],
            ],
        ],
    ],
];
```
:::

#### 轮转文件命名

文件名会自动添加日期后缀：

```text
app-2025-03-01.log
app-2025-03-02.log
app-2025-03-03.log
```

当前日期的日志文件会自动链接到 `app.log`。

#### 按需配置

```php
<?php

declare(strict_types=1);

use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'handlers' => [
                        [
                            'handler' => [
                                'class' => RotatingFileHandler::class,
                                'constructor' => [
                                    'filename' => __DIR__.'/../logs/app.log',
                                    'maxFiles' => 7,          // 保留 7 天
                                    'level' => Level::Debug,  // 日志级别
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
];
```

### SyslogHandler

系统日志处理器将日志发送到系统日志服务（syslog）。

#### 配置示例

在 `src/config.php` 中配置 SyslogHandler（注意配置在具名日志器上，root 不支持 `handlers`）：

```php
<?php

declare(strict_types=1);

use Monolog\Handler\SyslogHandler;
use Monolog\Level;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'syslog' => [
                    'handlers' => [
                        [
                            'handler' => [
                                'class' => SyslogHandler::class,
                                'constructor' => [
                                    'ident' => 'myapp',      // 应用标识
                                    'facility' => LOG_USER,  // 设施
                                    'level' => Level::Warning,
                                ],
                            ],
                        ],
                    ],
                ],
            ],

            // 让 App\ 下的类使用 syslog 日志器
            'logger' => [
                'App\\' => 'syslog',
            ],
        ],
    ],
];
```

### 自定义处理器

您可以通过实现 `Monolog\Handler\HandlerInterface` 接口创建自定义处理器。

#### 示例：数据库处理器

```php
<?php

declare(strict_types=1);

namespace App\Logger;

use Monolog\Handler\AbstractHandler;
use Monolog\LogRecord;
use PDO;

class DatabaseHandler extends AbstractHandler
{
    public function __construct(
        private readonly PDO $db,
        $level = \Monolog\Level::Debug,
        bool $bubble = true
    ) {
        parent::__construct($level, $bubble);
    }

    public function handle(LogRecord $record): bool
    {
        $stmt = $this->db->prepare(
            'INSERT INTO logs (level, message, context, created_at) VALUES (?, ?, ?, ?)'
        );

        return $stmt->execute([
            $record->level->name,
            $record->message,
            json_encode($record->context),
            $record->datetime->format('Y-m-d H:i:s'),
        ]);
    }
}
```

#### 使用自定义处理器

在 `src/config.php` 的具名日志器上配置自定义处理器：

```php
<?php

declare(strict_types=1);

use App\Logger\DatabaseHandler;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                // root 不支持 handlers，必须用具名日志器
                'db' => [
                    'handlers' => [
                        [
                            'handler' => DatabaseHandler::class,
                        ],
                    ],
                ],
            ],

            // 让 App\Repository\ 下的类使用 db 日志器
            'logger' => [
                'App\\Repository\\' => 'db',
            ],
        ],
    ],
];
```

如果需要依赖注入创建处理器实例，可以在配置类中创建 Bean，然后在配置文件中引用类名：

```php
<?php

declare(strict_types=1);

namespace App;

use App\Logger\DatabaseHandler;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

#[Configuration]
class LoggerConfiguration
{
    public function __construct(
        private readonly \PDO $db
    ) {
    }

    #[Bean]
    public function databaseLogHandler(): DatabaseHandler
    {
        return new DatabaseHandler($this->db);
    }
}
```

## Monolog 格式化器

### 格式化器概述

格式化器负责将日志记录转换为最终输出格式。每个处理器可以有一个格式化器。

Kuiper 内置支持以下常用格式化器：

| 格式化器 | 说明 | 使用场景 |
|---------|------|----------|
| `LineFormatter` | 单行文本格式 | 默认格式化器，适合文件和控制台输出 |
| `JsonFormatter` | JSON 格式 | 结构化日志，适合日志分析工具 |
| `HtmlFormatter` | HTML 表格格式 | Web 界面显示 |
| `NormalizerFormatter` | 标准化格式 | 处理复杂对象 |

### LineFormatter

行格式化器是默认的格式化器，将日志记录格式化为单行文本。

#### 基本配置

在 `src/config.php` 的具名日志器上配置 LineFormatter：

```php
<?php

declare(strict_types=1);

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'handlers' => [
                        [
                            'handler' => [
                                'class' => StreamHandler::class,
                                'constructor' => [
                                    'stream' => 'php://stderr',
                                ],
                            ],
                            'formatter' => [
                                'class' => LineFormatter::class,
                                'constructor' => [
                                    'format' => "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n",
                                    'allowInlineLineBreaks' => true,
                                ],
                            ],
                        ],
                    ],
                ],
            ],

            'logger' => [
                'App\\' => 'app',
            ],
        ],
    ],
];
```

#### 格式变量

LineFormatter 支持以下变量：

| 变量 | 说明 |
|------|------|
| `%datetime%` | 日志时间 |
| `%channel%` | 日志通道名称 |
| `%level_name%` | 日志级别名称 |
| `%message%` | 日志消息 |
| `%context%` | 上下文数据 |
| `%extra%` | 额外数据（由处理器添加） |

#### 自定义格式

```php
<?php

declare(strict_types=1);

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'handlers' => [
                        [
                            'handler' => [
                                'class' => StreamHandler::class,
                                'constructor' => [
                                    'stream' => 'php://stderr',
                                ],
                            ],
                            'formatter' => [
                                'class' => LineFormatter::class,
                                'constructor' => [
                                    'format' => "[%datetime%] %level_name%: %message%\n",
                                    'allowInlineLineBreaks' => true,
                                    'includeStacktraces' => true,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
];
```

输出示例：
```text
[2025-03-03 10:30:45] INFO: User logged in
[2025-03-03 10:30:46] ERROR: Database query failed
```

### JsonFormatter

JSON 格式化器将日志记录格式化为 JSON，适合日志分析工具（如 ELK、Splunk）。

#### 基本配置

在 `src/config.php` 的具名日志器上配置 JsonFormatter：

```php
<?php

declare(strict_types=1);

use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\RotatingFileHandler;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'handlers' => [
                        [
                            'handler' => [
                                'class' => RotatingFileHandler::class,
                                'constructor' => [
                                    'filename' => __DIR__.'/../logs/app.log',
                                    'maxFiles' => 30,
                                ],
                            ],
                            'formatter' => [
                                'class' => JsonFormatter::class,
                            ],
                        ],
                    ],
                ],
            ],

            'logger' => [
                'App\\' => 'app',
            ],
        ],
    ],
];
```

#### JSON 输出示例

```json
{
  "message": "User logged in",
  "context": {
    "user_id": 123
  },
  "level": 200,
  "level_name": "INFO",
  "channel": "app",
  "datetime": "2025-03-03T10:30:45.123456+00:00",
  "extra": {
    "pid": 12345,
    "cid": 2
  }
}
```

#### JsonFormatter 选项

```php
<?php

declare(strict_types=1);

use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'handlers' => [
                        [
                            'handler' => [
                                'class' => StreamHandler::class,
                                'constructor' => [
                                    'stream' => __DIR__.'/../logs/app.log',
                                ],
                            ],
                            'formatter' => [
                                'class' => JsonFormatter::class,
                                'constructor' => [
                                    'batchMode' => JsonFormatter::BATCH_MODE_JSON,
                                    'appendNewline' => true,
                                    'includeStacktraces' => true,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
];
```

### 自定义格式化器

您可以通过实现 `Monolog\Formatter\FormatterInterface` 接口创建自定义格式化器。

#### 示例：简洁文本格式化器

```php
<?php

declare(strict_types=1);

namespace App\Logger;

use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;

class SimpleTextFormatter implements FormatterInterface
{
    public function format(LogRecord $record): string
    {
        return sprintf(
            "[%s] %s: %s\n",
            $record->datetime->format('H:i:s'),
            $record->level_name,
            $record->message
        );
    }

    public function formatBatch(array $records): string
    {
        $message = '';
        foreach ($records as $record) {
            $message .= $this->format($record);
        }

        return $message;
    }
}
```

#### 使用自定义格式化器

在 `src/config.php` 的具名日志器上配置自定义格式化器：

```php
<?php

declare(strict_types=1);

use App\Logger\SimpleTextFormatter;
use Monolog\Handler\StreamHandler;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'handlers' => [
                        [
                            'handler' => [
                                'class' => StreamHandler::class,
                                'constructor' => [
                                    'stream' => 'php://stderr',
                                ],
                            ],
                            'formatter' => SimpleTextFormatter::class,
                        ],
                    ],
                ],
            ],

            'logger' => [
                'App\\' => 'app',
            ],
        ],
    ],
];
```

如果需要依赖注入创建格式化器实例，可以在配置类中创建 Bean：

```php
<?php

declare(strict_types=1);

namespace App;

use App\Logger\SimpleTextFormatter;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

#[Configuration]
class FormatterConfiguration
{
    #[Bean]
    public function simpleTextFormatter(): SimpleTextFormatter
    {
        return new SimpleTextFormatter();
    }
}
```

## 完整示例

### 生产环境日志配置

在 `src/config.php` 中配置生产环境日志：

```php
<?php

declare(strict_types=1);

use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;

return [
    'application' => [
        'logging' => [
            'path' => __DIR__.'/../logs',

            'loggers' => [
                // root 只支持 level/console/log_file/error_log_file/processors
                'root' => [
                    'level' => 'info',
                    'console' => false,
                    'log_file' => 'app.log',
                    'error_log_file' => 'error.log',
                ],

                // 需要多 handler / 自定义格式时，使用具名日志器
                'app' => [
                    'level' => 'info',

                    'handlers' => [
                        // 控制台输出
                        [
                            'handler' => [
                                'class' => StreamHandler::class,
                                'constructor' => [
                                    'stream' => 'php://stderr',
                                    'level' => Level::Debug,
                                ],
                            ],
                            'formatter' => [
                                'class' => LineFormatter::class,
                                'constructor' => [
                                    'format' => "[%datetime%] %channel%.%level_name%: %message% %context%\n",
                                    'allowInlineLineBreaks' => true,
                                ],
                            ],
                        ],

                        // 主日志文件（JSON 格式，便于分析）
                        [
                            'handler' => [
                                'class' => RotatingFileHandler::class,
                                'constructor' => [
                                    'filename' => __DIR__.'/../logs/app.log',
                                    'maxFiles' => 30,
                                    'level' => Level::Info,
                                ],
                            ],
                            'formatter' => [
                                'class' => JsonFormatter::class,
                                'constructor' => [
                                    'includeStacktraces' => true,
                                ],
                            ],
                        ],

                        // 错误日志文件（纯文本，便于快速查看）
                        [
                            'handler' => [
                                'class' => RotatingFileHandler::class,
                                'constructor' => [
                                    'filename' => __DIR__.'/../logs/error.log',
                                    'maxFiles' => 90,  // 错误日志保留更久
                                    'level' => Level::Error,
                                ],
                            ],
                            'formatter' => [
                                'class' => LineFormatter::class,
                                'constructor' => [
                                    'format' => "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n",
                                    'allowInlineLineBreaks' => true,
                                    'includeStacktraces' => true,
                                ],
                            ],
                        ],
                    ],
                ],
            ],

            // 让 App\ 下的类使用 app 日志器
            'logger' => [
                'App\\' => 'app',
            ],
        ],
    ],
];
```

### 多环境配置

使用环境变量在 `src/config.php` 中配置不同环境的日志：

```php
<?php

declare(strict_types=1);

use function kuiper\helper\env;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;

$isDev = env('APP_ENV') === 'dev';

return [
    'application' => [
        'logging' => [
            'path' => __DIR__.'/../logs',

            'loggers' => [
                'root' => [
                    'level' => $isDev ? 'debug' : 'info',
                    'console' => $isDev,
                ],

                // 自定义 handler 挂在具名日志器上（root 不支持 handlers）
                'app' => [
                    'level' => $isDev ? 'debug' : 'info',

                    'handlers' => $isDev
                        ? [  // 开发环境处理器
                            [
                                'handler' => [
                                    'class' => StreamHandler::class,
                                    'constructor' => [
                                        'stream' => 'php://stderr',
                                    ],
                                ],
                            ],
                        ]
                        : [  // 生产环境处理器
                            [
                                'handler' => [
                                    'class' => RotatingFileHandler::class,
                                    'constructor' => [
                                        'filename' => __DIR__.'/../logs/app.log',
                                        'maxFiles' => 30,
                                    ],
                                ],
                                'formatter' => [
                                    'class' => \Monolog\Formatter\JsonFormatter::class,
                                ],
                            ],
                        ],
                ],
            ],

            'logger' => [
                'App\\' => 'app',
            ],
        ],
    ],
];
```

## 最佳实践

### 1. 为不同的日志级别使用不同的处理器

在具名日志器上按级别拆分 handler：

```php
<?php

declare(strict_types=1);

use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'handlers' => [
                        // DEBUG 到 INFO 写入详细日志
                        [
                            'handler' => [
                                'class' => StreamHandler::class,
                                'constructor' => [
                                    'stream' => __DIR__.'/../logs/detailed.log',
                                    'level' => Level::Debug,
                                ],
                            ],
                        ],
                        // WARNING 及以上写入主日志
                        [
                            'handler' => [
                                'class' => RotatingFileHandler::class,
                                'constructor' => [
                                    'filename' => __DIR__.'/../logs/app.log',
                                    'maxFiles' => 30,
                                    'level' => Level::Warning,
                                ],
                            ],
                        ],
                    ],
                ],
            ],

            'logger' => [
                'App\\' => 'app',
            ],
        ],
    ],
];
```

### 2. 生产环境使用 JSON 格式

JSON 格式的日志更容易被日志分析工具处理：

```php
<?php

declare(strict_types=1);

use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\RotatingFileHandler;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'handlers' => [
                        [
                            'handler' => [
                                'class' => RotatingFileHandler::class,
                                'constructor' => [
                                    'filename' => __DIR__.'/../logs/app.log',
                                    'maxFiles' => 30,
                                ],
                            ],
                            'formatter' => [
                                'class' => JsonFormatter::class,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
];
```

### 3. 开发环境使用可读性强的格式

```php
<?php

declare(strict_types=1);

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'handlers' => [
                        [
                            'handler' => [
                                'class' => StreamHandler::class,
                                'constructor' => [
                                    'stream' => 'php://stderr',
                                ],
                            ],
                            'formatter' => [
                                'class' => LineFormatter::class,
                                'constructor' => [
                                    'format' => "[%datetime%] %level_name%: %message% %context%\n",
                                    'allowInlineLineBreaks' => true,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
];
```

### 4. 包含堆栈跟踪

在错误日志中包含堆栈跟踪：

```php
<?php

declare(strict_types=1);

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'app' => [
                    'handlers' => [
                        [
                            'handler' => [
                                'class' => StreamHandler::class,
                                'constructor' => [
                                    'stream' => 'php://stderr',
                                ],
                            ],
                            'formatter' => [
                                'class' => LineFormatter::class,
                                'constructor' => [
                                    'includeStacktraces' => true,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
];
```

## 下一步

- 了解如何使用 [日志处理器](processors.md) 增强日志数据
- 查看 [测试指南](testing.md) 了解日志测试方法
- 阅读 [Monolog 文档](https://github.com/Seldaek/monolog) 了解更多处理器和格式化器
