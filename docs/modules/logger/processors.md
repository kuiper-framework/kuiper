# 日志处理器

本文档介绍 Kuiper 日志系统中的处理器（Processors）使用方法。处理器用于在日志记录被发送到处理器之前增强或转换日志数据。

## 处理器概述

处理器是可插拔的组件，在日志记录被处理之前修改或增强日志数据。它们可以：

- 添加额外的上下文信息（如进程 ID、协程 ID）
- 转换日志消息内容
- 根据条件过滤或修改日志

### 执行顺序

处理器按照添加顺序执行（后添加的先执行）：

```text
日志记录 → Processor 3 → Processor 2 → Processor 1 → Handler
```

### 处理器与格式化器的区别

| 特性 | 处理器 (Processor) | 格式化器 (Formatter) |
|------|-------------------|---------------------|
| 执行时机 | 在 Handler 之前 | 在 Handler 内部 |
| 作用 | 修改/增强日志数据 | 格式化输出字符串 |
| 影响范围 | 所有使用该日志器的 Handler | 仅关联的 Handler |
| 数据操作 | 修改 LogRecord 对象 | 将 LogRecord 转换为字符串 |

## Kuiper 内置处理器

### ProcessIdProcessor

进程 ID 处理器向日志记录添加当前进程 ID。

#### 基本用法

```php
<?php

declare(strict_types=1);

use Monolog\Processor\ProcessIdProcessor;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'root' => [
                    'processors' => [
                        ProcessIdProcessor::class,
                    ],
                ],
            ],
        ],
    ],
];
```

#### 输出示例

```text
[2025-03-03 10:30:45] app.INFO: User logged in {"pid":12345}
```

#### 适用场景

- 单进程环境
- 传统 PHP-FPM 或 CLI 应用
- 不使用 Swoole 协程的应用

### CoroutineIdProcessor

协程 ID 处理器向日志记录添加进程 ID 和协程 ID，专为 Swoole 协程环境设计。

#### 基本用法

```php
<?php

declare(strict_types=1);

use kuiper\logger\processor\CoroutineIdProcessor;
use kuiper\swoole\coroutine\Coroutine;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'root' => [
                    'processors' => [
                        // Swoole 协程环境使用协程 ID 处理器
                        Coroutine::isEnabled()
                            ? CoroutineIdProcessor::class
                            : \Monolog\Processor\ProcessIdProcessor::class,
                    ],
                ],
            ],
        ],
    ],
];
```

#### 输出示例

```text
[2025-03-03 10:30:45] app.INFO: User logged in {"pid":12345,"cid":2}
```

其中：
- `pid`: 进程 ID
- `cid`: 协程 ID

#### 适用场景

- Swoole 协程环境
- 需要追踪协程执行流程
- 并发请求追踪

#### 源码分析

```php
<?php

declare(strict_types=1);

namespace kuiper\logger\processor;

use kuiper\swoole\coroutine\Coroutine;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

class CoroutineIdProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        foreach ($this->get() as $name => $val) {
            $record->extra[$name] = $val;
        }

        return $record;
    }

    public function get(): array
    {
        return array_filter([
            'pid' => getmypid(),
            'cid' => Coroutine::getCoroutineId(),  // 获取协程 ID
        ]);
    }
}
```

### JsonUnescapeUnicode

JSON Unicode 反转义处理器，将 JSON 中的 Unicode 转义序列转换为实际字符。

#### 基本用法

```php
<?php

declare(strict_types=1);

use kuiper\logger\processor\JsonUnescapeUnicode;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'root' => [
                    'processors' => [
                        JsonUnescapeUnicode::class,
                    ],
                ],
            ],
        ],
    ],
];
```

#### 示例

**输入：**
```json
{"message": "User name: \u4e2d\u6587"}
```

**输出：**
```json
{"message": "User name: 中文"}
```

#### 源码分析

```php
<?php

declare(strict_types=1);

namespace kuiper\logger\processor;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

class JsonUnescapeUnicode implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $result = preg_replace_callback('/\\\\u[0-9a-f]{4}/i', static function ($matches) {
            $str = '"'.$matches[0].'"';
            try {
                return json_decode($str, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                return $matches[0];
            }
        }, $record->message);

        return $record->with(message: $result);
    }
}
```

## 自定义处理器

### 创建自定义处理器

自定义处理器需要实现 `Monolog\Processor\ProcessorInterface` 接口：

```php
<?php

declare(strict_types=1);

namespace App\Logger;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

class CustomProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        // 修改日志记录
        $record->extra['custom_field'] = 'custom_value';

        return $record;
    }
}
```

### 示例：用户上下文处理器

```php
<?php

declare(strict_types=1);

namespace App\Logger;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

class UserContextProcessor implements ProcessorInterface
{
    private ?array $currentUser = null;

    public function setCurrentUser(array $user): void
    {
        $this->currentUser = $user;
    }

    public function clearCurrentUser(): void
    {
        $this->currentUser = null;
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        if ($this->currentUser !== null) {
            $record->extra['user'] = [
                'id' => $this->currentUser['id'],
                'username' => $this->currentUser['username'],
            ];
        }

        return $record;
    }
}
```

### 示例：内存使用处理器

```php
<?php

declare(strict_types=1);

namespace App\Logger;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

class MemoryUsageProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $record->extra['memory'] = [
            'current' => memory_get_usage(true),
            'peak' => memory_get_peak_usage(true),
        ];

        return $record;
    }
}
```

### 使用自定义处理器

直接配置类（root 日志器支持 `processors`）：

```php
<?php

declare(strict_types=1);

use App\Logger\MemoryUsageProcessor;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'root' => [
                    'processors' => [
                        MemoryUsageProcessor::class,
                    ],
                ],
            ],
        ],
    ],
];
```

## Monolog 内置处理器

Kuiper 也支持 Monolog 内置的处理器：

### WebProcessor

添加 Web 请求信息：

```php
<?php

declare(strict_types=1);

use Monolog\Processor\WebProcessor;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'root' => [
                    'processors' => [
                        WebProcessor::class,
                    ],
                ],
            ],
        ],
    ],
];
```

添加的字段：
- `url`: 请求 URL
- `ip`: 客户端 IP
- `http_method`: HTTP 方法
- `server`: 服务器数据
- `referrer`: 引用页面

### IntrospectionProcessor

添加调用日志方法的位置信息：

```php
<?php

declare(strict_types=1);

use Monolog\Processor\IntrospectionProcessor;
use Monolog\Level;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'root' => [
                    'processors' => [
                        [
                            'class' => IntrospectionProcessor::class,
                            'constructor' => [
                                'level' => Level::Error,  // 仅错误级别添加
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
];
```

添加的字段：
- `file`: 调用日志的文件
- `line`: 调用日志的行号
- `class`: 调用日志的类
- `function`: 调用日志的函数

### TagProcessor

为日志记录添加标签：

```php
<?php

declare(strict_types=1);

namespace App;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;
use Monolog\Processor\TagProcessor;

#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function tagProcessor(): TagProcessor
    {
        return new TagProcessor(['api', 'payment']);
    }
}
```

## 完整示例

对于需要依赖注入的自定义处理器，在配置类中创建 Bean：

```php
<?php

declare(strict_types=1);

namespace App;

use App\Logger\UserContextProcessor;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

#[Configuration]
class ProcessorConfiguration
{
    #[Bean]
    public function userContextProcessor(): UserContextProcessor
    {
        return new UserContextProcessor();
    }
}
```

然后在 `src/config.php` 中引用这些处理器类名：

```php
<?php

declare(strict_types=1);

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'root' => [
                    'processors' => [
                        // ... 其他处理器
                        \App\Logger\UserContextProcessor::class,
                    ],
                ],
            ],
        ],
    ],
];
```

### 输出示例

```text
[2025-03-03 10:30:45] app.INFO: Processing payment {
  "pid": 12345,
  "cid": 2,
  "url": "/api/payment",
  "ip": "192.168.1.100",
  "request": {
    "method": "POST",
    "uri": "https://api.example.com/payment",
    "user_agent": "Mozilla/5.0"
  },
  "user": {
    "id": 42,
    "username": "john_doe"
  }
}
```

## 最佳实践

### 1. 按需添加处理器

只在需要时添加处理器，避免不必要的性能开销：

```php
<?php

declare(strict_types=1);

use function kuiper\helper\env;
use kuiper\logger\processor\CoroutineIdProcessor;
use kuiper\swoole\coroutine\Coroutine;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'root' => [
                    'processors' => array_filter([
                        // 仅在协程环境添加
                        Coroutine::isEnabled() ? CoroutineIdProcessor::class : null,

                        // 仅在生产环境添加
                        env('APP_ENV') === 'prod' ? \App\Logger\ProductionProcessor::class : null,
                    ]),
                ],
            ],
        ],
    ],
];
```

### 2. 处理器顺序很重要

将常用的、必需的处理器放在前面：

```php
<?php

declare(strict_types=1);

use kuiper\logger\processor\JsonUnescapeUnicode;
use kuiper\logger\processor\CoroutineIdProcessor;

return [
    'application' => [
        'logging' => [
            'loggers' => [
                'root' => [
                    'processors' => [
                        // 1. ID 处理器（始终需要）
                        CoroutineIdProcessor::class,

                        // 2. 请求上下文（Web 应用）
                        \App\Logger\RequestProcessor::class,

                        // 3. 用户上下文（需要认证）
                        \App\Logger\UserContextProcessor::class,

                        // 4. 特定场景处理器
                        JsonUnescapeUnicode::class,
                    ],
                ],
            ],
        ],
    ],
];
```

### 3. 避免处理器中的阻塞操作

处理器应该快速执行，避免阻塞：

```php
<?php

declare(strict_types=1);

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

// ❌ 不好：处理器中进行网络调用
class BadProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $userInfo = file_get_contents('https://api.example.com/user');  // 阻塞！
        $record->extra['user'] = $userInfo;

        return $record;
    }
}

// ✅ 好：预先获取信息
class GoodProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly array $userInfo
    ) {
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $record->extra['user'] = $this->userInfo;

        return $record;
    }
}
```

## 下一步

- 查看 [测试指南](testing.md) 了解日志测试方法
- 了解 [处理器和格式化器](handlers-formatters.md) 的更多内容
- 阅读 [Monolog 处理器文档](https://github.com/Seldaek/monolog/blob/main/doc/02-handlers-formatters-processors.md#processors)
