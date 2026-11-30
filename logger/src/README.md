# Kuiper Logger 组件

基于 Monolog 的强大日志组件,提供灵活的配置、依赖注入集成和 Swoole 协程支持。

## 特性

- ✅ **基于 Monolog**: 充分利用 Monolog 生态系统的强大功能
- ✅ **依赖注入集成**: 与 Kuiper DI 容器无缝集成
- ✅ **层次化配置**: 支持基于命名空间的日志配置
- ✅ **协程支持**: 与 Swoole 协程深度集成,支持协程 ID 追踪
- ✅ **性能优化**: 早期级别过滤避免不必要的日志构造开销
- ✅ **安全可靠**: 路径遍历防护、配置验证、权限检查

## 快速开始

### 基本使用

```php
use kuiper\logger\LoggerFactoryInterface;
use Psr\Log\LoggerInterface;

class MyService
{
    public function __construct(
        private readonly LoggerInterface $logger
    ) {
    }

    public function doSomething(): void
    {
        $this->logger->info('Starting operation');
        try {
            // 业务逻辑
            $this->logger->debug('Processing data', ['count' => 42]);
        } catch (\Exception $e) {
            $this->logger->error('Operation failed', ['exception' => $e->getMessage()]);
        }
    }
}
```

### 自动注入

实现 `LoggerAwareInterface` 即可自动注入:

```php
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;

class MyRepository implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function save(): void
    {
        $this->logger->info('Saving data');
    }
}
```

## 配置

### 环境变量

```bash
# 日志目录路径
LOGGING_PATH=/var/log/myapp

# 日志级别 (debug, info, notice, warning, error, critical, alert, emergency)
LOGGING_LEVEL=info

# 是否输出到控制台
LOGGING_CONSOLE=true

# 日志文件名
LOGGING_LOG_FILE=default.log

# 错误日志文件名
LOGGING_ERROR_LOG_FILE=error.log
```

### 配置文件

在 `src/config.php` 中配置:

```php
return [
    'application' => [
        'logging' => [
            'path' => __DIR__.'/../logs',  // 日志目录

            'loggers' => [
                'root' => [
                    'console' => true,           // 输出到控制台
                    'level' => 'info',           // 日志级别
                    'log_file' => 'app.log',     // 普通日志文件
                    'error_log_file' => 'error.log',  // 错误日志文件
                    'processors' => [
                        CoroutineIdProcessor::class,  // 或 ProcessIdProcessor::class
                    ],
                ],
            ],

            // 基于命名空间的日志级别配置
            'level' => [
                'App\\Service\\' => 'debug',        // Service 命名空间使用 debug 级别
                'App\\Controller\\' => 'info',       // Controller 命名空间使用 info 级别
                'App\\Service\\Database\\' => 'notice',  // Database 子命名空间使用 notice 级别
            ],

            // 将特定类分配到特定日志器
            'logger' => [
                'App\\Service\\Database\\' => 'database',  // 使用名为 'database' 的日志器
                'App\\Controller\\Api\\' => 'api',          // 使用名为 'api' 的日志器
            ],
        ],
    ],
];
```

### 自定义日志器

在 `src/container.php` 中定义额外的日志器:

```php
use kuiper\di\attribute\Configuration;

#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function loggingConfiguration(): array
    {
        return [
            'application' => [
                'logging' => [
                    'path' => basePath('/logs'),
                    'loggers' => [
                        'root' => [
                            'console' => env('APP_DEBUG') === 'true',
                            'level' => 'info',
                            'log_file' => 'app.log',
                            'error_log_file' => 'error.log',
                        ],
                        // 自定义日志器 - 数据库日志
                        'database' => [
                            'level' => 'debug',
                            'file' => 'database.log',
                        ],
                        // 自定义日志器 - API 访问日志
                        'api' => [
                            'level' => 'info',
                            'file' => 'api.log',
                        ],
                    ],
                ],
            ],
        ];
    }
}
```

### 自定义处理器和格式化器

```php
use Monolog\Handler\RotatingFileHandler;
use Monolog\Formatter\JsonFormatter;

#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function loggingConfiguration(): array
    {
        return [
            'application' => [
                'logging' => [
                    'path' => basePath('/logs'),
                    'loggers' => [
                        'root' => [
                            'console' => true,
                            'level' => 'info',
                            // 自定义处理器
                            'handlers' => [
                                [
                                    'handler' => [
                                        'class' => RotatingFileHandler::class,
                                        'constructor' => [
                                            'filename' => basePath('/logs/app.log'),
                                            'maxFiles' => 30,  // 保留 30 天
                                        ],
                                    ],
                                    'formatter' => [
                                        'class' => JsonFormatter::class,  // JSON 格式
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
```

## 高级功能

### 日志级别过滤

组件提供智能的日志级别过滤,在日志记录前就过滤掉低级别日志,避免不必要的字符串插值和对象序列化:

```php
// 配置为 INFO 级别
$logger->debug('This will NOT be logged');  // 完全不执行
$logger->info('This will be logged');       // 会记录

// 带上下文的日志
$user = ['id' => 123, 'name' => 'John'];
$logger->debug('User login', ['user' => $user]);  // 不会序列化 $user
```

### 协程支持

当使用 Swoole 协程时,会自动添加协程 ID 到日志记录中:

```php
use kuiper\swoole\coroutine\Coroutine;

// 自动检测并使用合适的处理器
'processors' => Coroutine::isEnabled()
    ? [CoroutineIdProcessor::class]
    : [ProcessIdProcessor::class],
```

日志输出示例:
```
[2025-01-14 10:30:45] app.INFO: User logged in {"pid":12345,"cid":2}
```

### 配置继承机制

配置按命名空间层次继承:

```php
'level' => [
    'App\\' => 'info',                          // 所有 App 命名空间
    'App\\Service\\' => 'debug',                // Service 覆盖为 debug
    'App\\Service\\Database\\' => 'notice',     // Database 子命名空间覆盖为 notice
],
```

对于类 `App\Service\Database\UserRepository`:
- 首先匹配 `App\Service\Database\` → 使用 `notice` 级别
- 如果没有找到,回退到 `App\Service\` → 使用 `debug` 级别
- 再回退到 `App\` → 使用 `info` 级别
- 最后使用默认配置

## 安全性

### 路径遍历防护

组件会验证所有日志文件路径,防止路径遍历攻击:

```php
// ❌ 会被拒绝
'log_file' => '../../etc/passwd'

// ✅ 正确的相对路径
'log_file' => 'logs/app.log'

// ✅ 子目录
'log_file' => 'logs/2025/01/app.log'
```

### 权限检查

组件会自动创建日志目录并检查写入权限:

```php
// 自动创建目录(如果不存在)
// 如果创建失败或无写入权限,抛出清晰的异常
```

## 性能优化

### 早期级别过滤

日志级别过滤发生在日志记录之前:

```php
// 配置为 INFO 级别
$logger->debug('Expensive operation: '.json_encode($largeData));
// json_encode 不会被执行!
```

### 静态级别映射

使用静态数组实现 O(1) 级别查找:

```php
private static array $LEVELS = [
    LogLevel::EMERGENCY => 1,
    LogLevel::ALERT => 2,
    // ...
];
```

## API 参考

### LoggerFactoryInterface

```php
interface LoggerFactoryInterface
{
    /**
     * 创建日志器实例
     *
     * @param null|string $className 类名,或 null 返回根日志器
     *
     * @return LoggerInterface 日志器实例
     */
    public function create(?string $className = null): LoggerInterface;
}
```

### Logger

包装 Monolog 日志器,添加级别过滤功能:

```php
class Logger extends AbstractLogger
{
    /**
     * 获取日志级别对应的数值
     *
     * @param string $level 日志级别名称
     *
     * @return int|null 级别数值,或 null 如果无效
     */
    public static function getLevel(string $level): ?int;

    /**
     * 返回空日志器(丢弃所有日志)
     *
     * @return LoggerInterface 空日志器
     */
    public static function nullLogger(): LoggerInterface;
}
```

## 最佳实践

### 1. 使用适当的日志级别

```php
$logger->debug('详细调试信息');      // 开发调试
$logger->info('常规信息');           // 重要流程节点
$logger->notice('正常但值得注意');   // 非标准情况
$logger->warning('警告');           // 潜在问题
$logger->error('错误');             // 需要关注的错误
$logger->critical('严重错误');       // 系统级问题
```

### 2. 包含上下文信息

```php
// ✅ 好的做法
$logger->error('Database query failed', [
    'query' => $sql,
    'params' => $params,
    'error' => $e->getMessage(),
]);

// ❌ 不好的做法
$logger->error('Database query failed: '.$sql.' with params: '.json_encode($params));
```

### 3. 为不同模块配置不同级别

```php
'level' => [
    'App\\Controller\\' => 'info',       // 控制器只需 info 级别
    'App\\Service\\Database\\' => 'debug', // 数据库操作需要详细日志
    'App\\Api\\Client\\' => 'notice',     // API 客户端减少日志量
],
```

### 4. 使用专用日志器

```php
'loggers' => [
    'root' => [...],
    'database' => [              // 数据库专用日志器
        'file' => 'database.log',
        'level' => 'debug',
    ],
    'api' => [                   // API 访问专用日志器
        'file' => 'api.log',
        'level' => 'info',
    ],
],
```

## 故障排查

### 日志文件未创建

1. 检查目录权限:
   ```bash
   ls -la logs/
   ```

2. 检查配置路径:
   ```php
   var_dump($config['application']['logging']['path']);
   ```

3. 查看异常信息:
   ```php
   try {
       $logger = $loggerFactory->create();
   } catch (\InvalidArgumentException $e) {
       echo $e->getMessage();
   }
   ```

### 日志级别不生效

1. 检查命名空间匹配:
   ```php
   // 确保使用完整的命名空间
   $logger = $loggerFactory->create('App\\Service\\MyService');
   ```

2. 查看实际使用的日志器:
   ```php
   var_dump($loggerFactory->getLoggers());
   ```

## 更多资源

- [PSR-3: Logger Interface](https://www.php-fig.org/psr/psr-3/)
- [Monolog 文档](https://github.com/Seldaek/monolog)
- [Kuiper 框架文档](https://kuiper-framework.github.io/)
