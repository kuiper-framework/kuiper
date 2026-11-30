# 日志模块

Kuiper 框架的日志模块基于强大的 [Monolog](https://github.com/Seldaek/monolog) 库构建，提供了灵活、可配置的日志解决方案，完全符合 PSR-3 日志接口标准。

## 特性

- **基于 Monolog**: 充分利用 Monolog 生态系统的强大功能，支持丰富的处理器和格式化器
- **依赖注入集成**: 与 Kuiper DI 容器无缝集成，支持自动注入
- **层次化配置**: 支持基于命名空间的日志级别配置，实现细粒度控制
- **协程支持**: 与 Swoole 协程深度集成，支持协程 ID 追踪
- **性能优化**: 早期级别过滤避免不必要的日志构造开销
- **安全可靠**: 路径遍历防护、配置验证、权限检查

## 快速开始

### 基本使用

在 Kuiper 框架中，日志记录非常简单。只需在类的构造函数中注入 `LoggerInterface`：

```php
<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;

class UserService
{
    public function __construct(
        private readonly LoggerInterface $logger
    ) {
    }

    public function createUser(string $name, string $email): void
    {
        $this->logger->info('Creating user', [
            'name' => $name,
            'email' => $email,
        ]);

        try {
            // 创建用户逻辑
            $this->logger->info('User created successfully', [
                'name' => $name,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to create user', [
                'name' => $name,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }
}
```

### 实现 LoggerAwareInterface

如果不想在构造函数中注入日志器，可以实现 `LoggerAwareInterface`，框架会自动注入日志器：

```php
<?php

declare(strict_types=1);

namespace App\Repository;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

class UserRepository implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function save(array $data): bool
    {
        $this->logger->info('Saving user data', $data);

        // 保存逻辑
        return true;
    }
}
```

### 日志级别

Kuiper 支持标准的 PSR-3 日志级别（从低到高）：

```php
$logger->debug('详细调试信息，仅在开发时使用');
$logger->info('常规信息，记录重要的流程节点');
$logger->notice('正常但值得注意的事件');
$logger->warning('警告信息，表示潜在问题');
$logger->error('错误信息，需要关注但不需要立即处理');
$logger->critical('严重错误，系统组件不可用');
$logger->alert('必须立即采取行动的警报');
$logger->emergency('系统不可用的紧急情况');
```

## 架构概览

```mermaid
graph TB
    subgraph 应用层
        A1[应用类 UserService<br/>注入 LoggerInterface]
        A2[应用类 UserRepository<br/>实现 LoggerAwareInterface]
    end

    subgraph 工厂层
        LFI[LoggerFactoryInterface<br/>日志器工厂接口]
        LF[LoggerFactory<br/>创建和管理日志器实例<br/>处理层次化配置<br/>日志级别过滤]
    end

    subgraph 日志器层
        RL[Root Logger<br/>默认日志器]
        DL[Database Logger<br/>数据库专用]
        AL[API Logger<br/>API 访问专用]
    end

    subgraph Monolog 组件层
        H[Handler<br/>输出目标<br/>StreamHandler/SyslogHandler等]
        P[Processor<br/>增强数据<br/>ProcessIdProcessor等]
        F[Formatter<br/>格式化日志<br/>LineFormatter/JsonFormatter等]
    end

    A1 -->|依赖注入| LFI
    A2 -->|LoggerAware| LFI

    LFI -->|实现| LF

    LF -->|创建| RL
    LF -->|创建| DL
    LF -->|创建| AL

    RL --> H
    DL --> H
    AL --> H

    RL --> P
    DL --> P
    AL --> P

    RL --> F
    DL --> F
    AL --> F
```

**数据流向说明**：

1. **应用层**: 业务类通过依赖注入获取 `LoggerInterface`
2. **工厂层**: `LoggerFactory` 负责创建和管理日志器实例，处理层次化配置
3. **日志器层**: 不同用途的命名日志器（Root、Database、API）
4. **Monolog 组件**: 处理器（Handler）负责输出，处理器（Processor）增强数据，格式化器（Formatter）格式化日志

## 配置方式

Kuiper 提供了多种配置日志系统的方式：

```mermaid
flowchart LR
    A[配置需求] --> B{选择配置方式}

    B -->|简单快速| C[环境变量]
    B -->|详细配置| D[配置文件<br/>src/config.php]
    B -->|高级场景| E[配置类<br/>#64;Configuration]

    C --> F[LoggerConfiguration<br/>自动解析]
    D --> F
    E --> G[#64;Bean 方法]

    F --> H[LoggerFactory<br/>创建日志器]
    G --> H

    H --> I[应用使用<br/>注入 LoggerInterface]
```

### 配置值来源

配置值按以下方式确定：

1. **配置文件 (src/config.php)**: 所有配置值都在配置文件中定义
2. **env() 函数**: 在配置文件中读取环境变量，`env('LOGGING_LEVEL', 'info')` 表示有环境变量则使用，否则用默认值。注意 `env()` 是函数，需要用 `use function kuiper\helper\env;` 导入（`use kuiper\helper\env;` 只能导入类，会报错）
3. **Configuration 类默认值**: 框架模块提供的默认配置

```php
<?php

declare(strict_types=1);

// src/config.php 中定义日志配置
use function kuiper\helper\env;

return [
    'application' => [
        'logging' => [
            'path' => env('LOGGING_PATH', __DIR__.'/../logs'),

            'loggers' => [
                'root' => [
                    // env() 在配置文件中使用，读取环境变量或使用默认值
                    'level' => env('LOGGING_LEVEL', 'info'),
                ],
            ],
        ],
    ],
];
```

详细的配置说明请参阅 [配置指南](configuration.md)。

## 文档导航

- [配置指南](configuration.md) - 详细的日志配置方法
- [处理器和格式化器](handlers-formatters.md) - Monolog 处理器和格式化器使用
- [日志处理器](processors.md) - 日志数据增强和转换
- [测试](testing.md) - 日志模块测试方法

## 最佳实践

### 1. 选择合适的日志级别

```php
// DEBUG: 详细的调试信息，通常仅在开发环境使用
$logger->debug('Query execution time', ['time' => $elapsed]);

// INFO: 重要的业务流程节点
$logger->info('Order created', ['order_id' => $orderId]);

// WARNING: 潜在的问题，但系统仍可继续运行
$logger->warning('Database connection slow', ['time' => $elapsed]);

// ERROR: 错误，需要关注但不影响系统继续运行
$logger->error('Payment gateway timeout', ['order_id' => $orderId]);
```

### 2. 包含结构化上下文

```php
// 推荐：使用数组传递结构化数据
$logger->info('User logged in', [
    'user_id' => $userId,
    'ip' => $request->getIp(),
    'user_agent' => $request->getUserAgent(),
]);

// 避免：字符串拼接
$logger->info("User {$userId} logged in from {$request->getIp()}");
```

### 3. 为不同模块配置不同的日志器

```php
<?php

declare(strict_types=1);

// src/config.php
return [
    'application' => [
        'logging' => [
            'path' => __DIR__.'/../logs',

            'loggers' => [
                'root' => [
                    'level' => 'info',
                    'log_file' => 'app.log',
                    'error_log_file' => 'error.log',
                ],
                'database' => [      // 数据库专用日志器
                    'level' => 'debug',
                    // 非根日志器的 file 不会拼接 logging.path，必须写完整路径
                    'file' => __DIR__.'/../logs/database.log',
                ],
                'api' => [           // API 访问专用日志器
                    'level' => 'info',
                    'file' => __DIR__.'/../logs/api.log',
                ],
            ],

            // 将类分配到这个命名空间对应的日志器
            'logger' => [
                'App\\Service\\Database\\' => 'database',
                'App\\Controller\\Api\\' => 'api',
            ],
        ],
    ],
];
```

## 性能优化

### 日志记录流程

```mermaid
sequenceDiagram
    participant App as 应用类
    participant Logger as Logger
    participant Factory as LoggerFactory
    participant Monolog as Monolog Logger
    participant Handler as Handler
    participant Formatter as Formatter

    App->>Logger: $logger->info('message', $context)
    Logger->>Logger: 检查日志级别
    alt 级别未启用
        Logger-->>App: (跳过，不执行)
    else 级别启用
        Logger->>Logger: 应用 LoggerInterface 包装
        Logger->>Monolog: 添加记录到 Handler
        Monolog->>Handler: 检查 Handler 级别
        alt Handler 级别不匹配
            Handler-->>Monolog: (跳过)
        else Handler 级别匹配
            Monolog->>Formatter: 格式化消息
            Formatter-->>Monolog: 返回格式化字符串
            Monolog->>Handler: 写入输出流
            Handler-->>App: 完成
        end
    end
```

### 早期级别过滤

Kuiper 的日志系统在日志记录前就进行级别检查，避免不必要的字符串操作和对象序列化：

```php
// 如果配置为 INFO 级别，下面的 DEBUG 日志完全不会执行
$logger->debug('Expensive operation: '.json_encode($largeData));
```

### 协程环境优化

在 Swoole 协程环境下，系统会自动使用 `CoroutineIdProcessor` 来追踪协程 ID，而不是进程 ID。

## 相关资源

- [PSR-3: Logger Interface](https://www.php-fig.org/psr/psr-3/)
- [Monolog 文档](https://github.com/Seldaek/monolog)
- [Swoole 协程文档](https://www.swoole.com/docs/document)
