# 故障排查指南

本文档提供常见问题的诊断和解决方案，帮助开发者快速定位和解决问题。

## 目录

- [常见错误和解决方案](#常见错误和解决方案)
- [调试技巧指南](#调试技巧指南)
- [性能问题诊断](#性能问题诊断)
- [日志分析方法](#日志分析方法)

## 常见错误和解决方案

### 安装问题

#### Composer 依赖安装失败

**症状**：
```
composer install
Your requirements could not be resolved to an installable set of packages.
```

**可能原因**：
1. PHP 版本不符合要求（需要 PHP 8.1+）
2. 缺少必要的 PHP 扩展
3. Composer 版本过旧

**解决方案**：

```bash
# 检查 PHP 版本
php -v

# 检查必需的扩展
php -m | grep -E "curl|json|mbstring|pdo"

# 更新 Composer
composer self-update

# 清除缓存并重新安装
composer clear-cache
composer install --prefer-dist
```

#### Swoole 扩展安装失败

**症状**：
```
pecl install swoole
configure: error: Cannot find php-config
```

**可能原因**：
1. 缺少 PHP 开发头文件
2. 没有编译工具

**解决方案**：

```bash
# Ubuntu/Debian
sudo apt-get install php-dev php-pear build-essential

# CentOS/RHEL
sudo yum install php-devel php-pear gcc make

# 重新安装 Swoole
pecl install swoole
```

### 配置错误

#### 容器构建失败

**症状**：
```
Kuiper\Di\Exception\DefinitionNotFoundException: Entry not found
```

**可能原因**：
1. Bean 定义缺失
2. 组件扫描路径错误
3. 配置类未加载

**解决方案**：

```php
// 检查 src/container.php 配置
return [
    'component_scan' => [
        'App\\attributes',  // 确保路径正确
    ],
    'configuration' => [
        AppConfiguration::class,  // 确保配置类存在
    ],
];

// 检查配置类是否存在
#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function myService(): MyService
    {
        return new MyService();
    }
}
```

#### 环境变量未生效

**症状**：
```
$_ENV['APP_ENV'] 为空或默认值
```

**可能原因**：
1. `.env` 文件路径不正确
2. `.env` 文件格式错误
3. 运行时禁用了 dotenv（`disable_dotenv => true`），或 `.env` 不在 runtime 查找的路径上

**解决方案**：

v0.9 由 `symfony/runtime` + `symfony/dotenv` 自动加载项目根目录的 `.env`，
**不需要**再手动调用 dotenv 库（`Dotenv::createImmutable(...)->load()` 之类的代码可以删掉）。

```bash
# 检查 .env 文件位置（应在项目根目录）
ls -la .env

# 格式正确（无引号，KEY=VALUE）
APP_ENV=prod
APP_NAME=myapp
```

若仍读不到，检查入口是否引入了 `vendor/autoload_runtime.php`，
以及 runtime 选项里是否传了 `disable_dotenv => true`；
另外注意 `getenv()` 读不到 `.env` 的值，请用 `kuiper\helper\env()` 或 `$_ENV`。

### 运行时错误

#### 路由未找到

**症状**：
```
404 Not Found
路由 /users/{id} 无法匹配
```

**可能原因**：
1. 路由属性未正确使用
2. 控制器未注册为组件
3. 路径参数格式错误

**解决方案**：

```php
// 确保控制器有 @Controller
#[Controller]
class UserController
{
    // 路由路径以 / 开头
    #[GetMapping('/users/{id}')]
    public function get(int $id): array
    {
        return ['id' => $id];
    }
}

// 检查路由是否注册
// 查看日志中的路由表
```

#### 依赖注入失败

**症状**：
```
Entry "kuiper\di\Container" cannot be resolved
```

**可能原因**：
1. 构造函数参数类型提示缺失
2. 接口没有绑定到实现
3. 循环依赖

**解决方案**：

```php
// 确保有类型提示
public function __construct(
    private UserRepository $repository  // 必须有类型
) {
}

// 为接口绑定实现
#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function userRepository(): UserRepositoryInterface
    {
        return new UserRepository();
    }
}
```

### 模块特定问题

#### 缓存模块问题

**Redis 连接失败**

**症状**：
```
Connection refused [tcp://127.0.0.1:6379]
```

**解决方案**：

```php
// 检查 Redis 配置
return [
    'cache' => [
        'redis' => [
            'host' => '127.0.0.1',
            'port' => 6379,
            'password' => null,  // 如果有密码
            'database' => 0,
        ],
    ],
];

// 测试连接
redis-cli ping
```

**缓存键冲突**

**症状**：不同模块的缓存数据互相覆盖

**解决方案**：

```php
// 使用命名空间
$cacheKey = sprintf('module:user:%d', $userId);

// 或使用带命名空间的缓存
$cache = new NamespaceCache($redisCache, 'users');
```

#### 日志模块问题

**日志文件未创建**

**症状**：日志目录不存在或无写入权限

**解决方案**：

```bash
# 创建日志目录
mkdir -p logs

# 设置权限
chmod 755 logs

# 检查配置
return [
    'logging' => [
        'path' => __DIR__ . '/../logs',
    ],
];
```

**协程日志上下文丢失**

**症状**：日志中的协程 ID 不一致

**解决方案**：

```php
// 使用协程感知的日志处理器
#[Configuration]
class LoggingConfiguration
{
    #[Bean]
    public function loggerFactory(): LoggerFactoryInterface
    {
        return new CoroutineAwareLoggerFactory();
    }
}
```

#### RPC 模块问题

**服务发现失败**

**症状**：
```
ServiceNotFoundException: Cannot resolve endpoint for user-service
```

**解决方案**：

```php
// 检查服务发现配置
#[Configuration]
class RpcConfiguration
{
    #[Bean]
    public function serviceDiscovery(): ServiceDiscoveryInterface
    {
        // 使用固定地址
        return new FixedAddressServiceDiscovery([
            'user-service' => 'tcp://127.0.0.1:8080',
        ]);
    }
}
```

**连接池耗尽**

**症状**：
```
PoolTimeoutException: No available connections in pool
```

**解决方案**：

```php
// 增加连接池大小
$poolConfig = new PoolConfig(
    maxConnections: 200,  // 增加最大连接数
    minConnections: 20,
    waitTimeout: 10,      // 增加等待超时
);
```

#### Swoole 模块问题

**协程死锁**

**症状**：应用卡死，无响应

**解决方案**：

```php
// 检测协程死锁
Swoole\Coroutine::stats();

// 避免在协程中使用同步阻塞函数
// 使用 Swoole\Coroutine\Client 而不是 stream_socket_client
```

**内存泄漏**

**症状**：内存持续增长

**解决方案**：

```bash
# 检查内存使用
php swoole.php memory

# 定期释放资源
#[Scheduled('*/1 * * * *')]
public function cleanup(): void
{
    gc_collect_cycles();
    $this->connectionPool->flushIdle();
}
```

## 调试技巧指南

### 启用调试模式

**开发环境启用调试**：

```php
// src/config.php
return [
    'app' => [
        'debug' => ($_ENV['APP_ENV'] ?? 'dev') === 'dev',
        'env' => $_ENV['APP_ENV'] ?? 'dev',
    ],
];
```

**查看详细错误信息**：

```php
#[Controller]
class ErrorController
{
    #[ErrorHandler]
    public function handle(\Throwable $e): ResponseInterface
    {
        if ($this->isDebug()) {
            // 开发环境：显示详细错误
            return $this->jsonResponse([
                'error' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ], 500);
        } else {
            // 生产环境：隐藏详细信息
            return $this->jsonResponse([
                'error' => 'Internal server error',
            ], 500);
        }
    }

    private function isDebug(): bool
    {
        return ($_ENV['APP_ENV'] ?? 'dev') === 'dev';
    }
}
```

### 日志分析

**启用调试日志**：

```php
return [
    'logging' => [
        'level' => 'debug',  // 开发环境使用 debug
        'path' => __DIR__ . '/../logs',
    ],
];
```

**添加上下文信息**：

```php
use kuiper\di\attribute\Service;
#[Service]
class UserService
{
    public function __construct(
        private LoggerInterface $logger
    ) {
    }

    public function getUser(int $id): ?User
    {
        $this->logger->debug('Getting user', [
            'user_id' => $id,
            'method' => __METHOD__,
        ]);

        // ...
    }
}
```

### 断点调试

**使用 Xdebug**：

```bash
# 安装 Xdebug
pecl install xdebug

# 配置 php.ini
[xdebug]
zend_extension=xdebug.so
xdebug.mode=debug
xdebug.start_with_request=yes
xdebug.client_port=9003
```

**IDE 配置（VSCode）**：

```json
{
    "version": "0.2.0",
    "configurations": [
        {
            "name": "Listen for Xdebug",
            "type": "php",
            "request": "launch",
            "port": 9003
        }
    ]
}
```

### 性能分析工具

**使用 XHProf**：

```bash
# 安装 XHProf
pecl install xhprof

# 在代码中启用
xhprof_enable(XHPROF_FLAGS_CPU + XHPROF_FLAGS_MEMORY);

// 执行代码

$data = xhprof_disable();
// 分析 $data
```

**使用 Blackfire**：

```bash
# 安装 Blackfire Agent
# 在代码中启用
blackfire_start();

// 执行代码

blackfire_end();
```

### 请求追踪

**添加请求 ID**：

```php
use kuiper\di\attribute\Component;
#[Component]
class RequestIdMiddleware
{
    #[Middleware(priority: 100)]
    public function addRequestId(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $requestId = $request->getHeaderLine('X-Request-ID') ?: $this->generateRequestId();
        $request = $request->withAttribute('request_id', $requestId);

        $response = $handler->handle($request);

        return $response->withHeader('X-Request-ID', $requestId);
    }

    private function generateRequestId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
```

**使用分布式追踪**：

```php
use kuiper\di\attribute\Service;
#[Service]
class TracingService
{
    public function startSpan(string $name): Span
    {
        $span = new Span($name);
        $span->start();
        return $span;
    }

    public function endSpan(Span $span): void
    {
        $span->finish();
        $this->logger->info('Span completed', [
            'name' => $span->getName(),
            'duration' => $span->getDuration(),
        ]);
    }
}
```

## 性能问题诊断

### 缓存命中率低

**症状**：大量请求穿透缓存到数据库

**诊断**：

```php
use kuiper\di\attribute\Component;
#[Component]
class CacheMonitor
{
    public function __construct(
        private CacheItemPoolInterface $cache,
        private LoggerInterface $logger
    ) {
    }

    public function logCacheStats(): void
    {
        $stats = $this->cache->getStats();
        $hitRate = $stats->getHits() / ($stats->getHits() + $stats->getMisses());

        $this->logger->info('Cache stats', [
            'hits' => $stats->getHits(),
            'misses' => $stats->getMisses(),
            'hit_rate' => sprintf('%.2f%%', $hitRate * 100),
        ]);
    }
}
```

**解决方案**：

1. 增加缓存容量
2. 调整 TTL
3. 优化缓存键设计
4. 使用缓存预热

### 数据库查询慢

**症状**：响应时间长，数据库 CPU 高

**诊断**：

```sql
-- 启用慢查询日志
SET GLOBAL slow_query_log = 'ON';
SET GLOBAL long_query_time = 1;

-- 查看慢查询
SELECT * FROM mysql.slow_log;
```

**使用查询分析**：

```php
use kuiper\di\attribute\Component;
#[Component]
class QueryLogger
{
    public function __construct(
        private LoggerInterface $logger
    ) {
    }

    public function logQuery(string $sql, float $duration): void
    {
        if ($duration > 0.1) {  // 超过 100ms 记录
            $this->logger->warning('Slow query', [
                'sql' => $sql,
                'duration' => $duration,
            ]);
        }
    }
}
```

**解决方案**：

1. 添加索引
2. 优化查询语句
3. 使用查询缓存
4. 分页加载大数据集

### 内存泄漏

**症状**：内存持续增长，最终 OOM

**诊断**：

```bash
# 检查内存使用
memory_get_usage(true);
memory_get_peak_usage(true);

# 使用 Xdebug 分析
xdebug_start_trace('/tmp/trace');
// 执行代码
xdebug_stop_trace();
```

**常见原因**：

1. 循环引用
2. 静态数组不断增长
3. 未释放的资源
4. 事件监听器未移除

**解决方案**：

```php
// 定期清理
#[Scheduled('*/5 * * * *')]
public function cleanup(): void
{
    gc_collect_cycles();

    // 清理过期缓存
    $this->cache->clearExpired();

    // 释放空闲连接
    $this->connectionPool->flushIdle();
}
```

### 连接池耗尽

**症状**：请求等待连接超时

**诊断**：

```php
use kuiper\di\attribute\Component;
#[Component]
class PoolMonitor
{
    public function __construct(
        private ConnectionPool $pool,
        private LoggerInterface $logger
    ) {
    }

    #[Scheduled('*/1 * * * *')]
    public function monitorPool(): void
    {
        $stats = $this->pool->getStats();

        $this->logger->info('Pool stats', [
            'active' => $stats->getActiveConnections(),
            'idle' => $stats->getIdleConnections(),
            'waiting' => $stats->getWaitingRequests(),
        ]);

        if ($stats->getWaitingRequests() > 10) {
            $this->logger->warning('Pool bottleneck detected');
        }
    }
}
```

**解决方案**：

1. 增加连接池大小
2. 减少连接持有时间
3. 使用连接复用
4. 检查连接泄漏

### 协程阻塞

**症状**：Swoole 应用性能差

**诊断**：

```php
// 检查协程状态
Swoole\Coroutine::stats();

// 检测阻塞调用
Swoole\Runtime::enableHook(SWOOLE_HOOK_ALL);

// 记录协程切换
swoole_set_coroutine_flags(SWOOOLE_COROUTINE_TRACE);
```

**解决方案**：

1. 避免使用阻塞函数
2. 使用协程客户端
3. 合理设置协程数量
4. 监控协程调度

## 日志分析方法

### 日志级别配置

**生产环境使用 INFO 级别**：

```php
return [
    'logging' => [
        'level' => $_ENV['LOG_LEVEL'] ?? 'info',
        'handlers' => [
            'file' => [
                'level' => 'info',
                'path' => __DIR__ . '/../logs/app.log',
            ],
            'error' => [
                'level' => 'error',
                'path' => __DIR__ . '/../logs/error.log',
            ],
        ],
    ],
];
```

**开发环境使用 DEBUG 级别**：

```php
return [
    'logging' => [
        'level' => 'debug',
        'handlers' => [
            'console' => [
                'level' => 'debug',
            ],
        ],
    ],
];
```

### 日志过滤

**按模块过滤**：

```php
use kuiper\di\attribute\Component;
#[Component]
class ModuleLogger
{
    public function __construct(
        private LoggerInterface $logger
    ) {
    }

    public function logUserAction(string $action, array $context): void
    {
        $this->logger->info('User action', [
            'module' => 'user',
            'action' => $action,
            ...$context,
        ]);
    }
}
```

**按请求过滤**：

```bash
# 使用 grep 过滤特定请求
grep "request_id: abc123" logs/app.log

# 使用 jq 处理 JSON 日志
cat logs/app.log | jq 'select(.request_id == "abc123")'
```

### 日志聚合

**使用 ELK Stack**：

```yaml
# filebeat.yml
filebeat.inputs:
  - type: log
    paths:
      - /var/log/kuiper/*.log
    json.keys_under_root: true

output.elasticsearch:
  hosts: ["localhost:9200"]
```

**使用 Loki**：

```yaml
# promtail-config.yml
server:
  http_listen_port: 9080

positions:
  filename: /tmp/positions.yaml

scrape_configs:
  - job_name: kuiper
    static_configs:
      - targets:
          - localhost
        labels:
          job: kuiper
          __path__: /var/log/kuiper/*.log
```

### 日志可视化

**使用 Grafana**：

```bash
# 安装 Grafana
docker run -d -p 3000:3000 grafana/grafana

# 添加 Loki 数据源
# 创建仪表板查看日志
```

**使用 Kibana**：

```bash
# 安装 Kibana
docker run -d -p 5601:5601 kibana:latest

# 创建索引模式
# 创建可视化仪表板
```

### 日志分析工具

**使用 goaccess**：

```bash
# 实时分析日志
tail -f logs/app.log | goaccess -
```

**使用 logcli**：

```bash
# 查询日志
logcli query '{app="kuiper"} | line_format "{{.message}}"'

# 统计错误数量
logcli query '{app="kuiper", level="error"} | count'
```

## 总结

有效的故障排查需要：

1. **系统化的方法**：从症状到原因，从原因到解决方案
2. **合适的工具**：日志、调试器、性能分析器
3. **良好的监控**：提前发现问题，快速定位
4. **文档记录**：记录问题和解决方案，避免重复踩坑

## 相关文档

- [日志模块](/modules/logger/)
- [缓存模块](/modules/cache/)
- [RPC 模块](/modules/rpc/)
- [Swoole 模块](/modules/swoole/)
- [最佳实践](/guide/best-practices)
