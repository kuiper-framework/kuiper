# Swoole 模块

Kuiper Swoole 模块提供了对 Swoole 扩展的深度集成，包括协程支持、连接池管理和高性能特性。

## 特性

- ✅ **协程支持**: 完整的 Swoole 协程集成，包括协程检测和上下文管理
- ✅ **连接池**: 高效的连接池实现，支持连接复用、健康检查和自动管理
- ✅ **协程通道**: Channel 和 SplQueueChannel，协程和非协程环境自动适配
- ✅ **协程原语**: Lock、Counter 等并发原语支持
- ✅ **自动检测**: 自动检测协程环境，智能选择最佳实现
- ✅ **生命周期管理**: 连接池生命周期监听和回调
- ✅ **性能监控**: 连接池统计和性能监控
- ✅ **灵活配置**: 丰富的连接池配置选项

## 架构

Swoole 模块的核心组件：

```text
SwooleHelper
    ├── 协程支持 (Coroutine)
    │   ├── isEnabled() - 检测协程环境
    │   ├── getCoroutineId() - 获取协程 ID
    │   ├── getContext() - 获取协程上下文
    │   └── defer() - 延迟执行
    ├── 连接池 (ConnectionPool)
    │   ├── DefaultConnectionPool - 默认连接池
    │   ├── PoolConfig - 连接池配置
    │   ├── Connection - 连接对象
    │   └── PoolStatistics - 统计信息
    ├── 协程通道 (Channel)
    │   ├── Channel - Swoole Channel
    │   └── SplQueueChannel - SPL 队列通道
    └── 并发原语
        ├── Lock - 锁
        └── Counter - 计数器
```

## 快速开始

### 基本协程检测

```php
<?php

declare(strict_types=1);

use kuiper\swoole\SwooleHelper;
use kuiper\swoole\coroutine\Coroutine;

// 检查 Swoole 是否可用
if (SwooleHelper::isEnabled()) {
    echo "Swoole 扩展已安装\n";
}

// 检查是否在协程环境中
if (Coroutine::isEnabled()) {
    echo "当前运行在协程环境中\n";
    echo "协程 ID: " . Coroutine::getCoroutineId() . "\n";
} else {
    echo "当前运行在传统 PHP 环境中\n";
}
```

### 使用连接池

```php
<?php

declare(strict_types=1);

use kuiper\swoole\pool\DefaultConnectionPool;
use kuiper\swoole\pool\PoolConfig;

// 创建连接池配置
$config = new PoolConfig([
    'min_connections' => 2,
    'max_connections' => 10,
    'connect_timeout' => 5.0,
    'wait_timeout' => 3.0,
]);

// 创建连接池
$pool = new DefaultConnectionPool(
    'my-pool',
    function (int $connId) {
        // 连接创建工厂函数
        $connection = new PDO('mysql:host=localhost;dbname=test', 'user', 'password');
        return $connection;
    },
    $config
);

// 获取连接
$connection = $pool->take();
try {
    // 使用连接
    $result = $connection->query('SELECT * FROM users');
} finally {
    // 释放连接（协程环境下自动释放）
    $pool->release($connection);
}

// 关闭连接池
$pool->close();
```

### 协程上下文

```php
<?php

declare(strict_types=1);

use kuiper\swoole\coroutine\Coroutine;

// 获取当前协程上下文
$context = Coroutine::getContext();

// 存储数据到上下文
$context['userId'] = 123;
$context['requestId'] = uniqid();

// 在同一协程中获取数据
echo "User ID: " . $context['userId'] . "\n";
echo "Request ID: " . $context['requestId'] . "\n";

// 获取其他协程的上下文
$otherCoroutineId = 2;
if (Coroutine::isEnabled()) {
    $otherContext = Coroutine::getContext($otherCoroutineId);
}
```

### 延迟执行

```php
<?php

declare(strict_types=1);

use kuiper\swoole\coroutine\Coroutine;

// 注册延迟执行的回调
Coroutine::defer(function () {
    echo "这个函数会在协程结束时执行\n";
    // 清理资源
});

// 正常执行代码
echo "执行主要逻辑\n";

// 当协程结束时，defer 的回调会自动执行
```

## Swoole 简介

Swoole 是一个 PHP 的异步、并行、高性能网络通信引擎，使用纯 C 语言编写，提供了 PHP 语言的异步多线程服务器，异步 TCP/UDP 网络客户端，异步 MySQL，数据库连接池，AsyncTask，消息队列，毫秒级定时器，异步文件读写，异步 DNS 查询。

### Swoole 主要特性

- **协程 (Coroutine)**: 轻量级线程，可以在一个进程中创建数十万个协程
- **通道 (Channel)**: 协程间的通信机制
- **并发原语**: 提供锁、计数器等并发控制工具
- **客户端**: 支持 TCP/UDP、HTTP、WebSocket 等协议
- **服务器**: 支持 TCP、UDP、HTTP、WebSocket 服务器
- **进程管理**: 提供多进程管理功能

## 使用场景

### 高并发 API 服务

```php
<?php

declare(strict_types=1);

use Swoole\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;

$server = new Server('0.0.0.0', 9501);

$server->on('request', function (Request $request, Response $response) {
    // 在协程环境中处理请求
    go(function () use ($request, $response) {
        // 并发执行多个任务
        $results = [];
        $channel = new \Swoole\Coroutine\Channel(2);

        // 任务 1
        go(function () use ($channel) {
            $result = queryDatabase();
            $channel->push($result);
        });

        // 任务 2
        go(function () use ($channel) {
            $result = callExternalApi();
            $channel->push($result);
        });

        // 收集结果
        for ($i = 0; $i < 2; $i++) {
            $results[] = $channel->pop();
        }

        $response->end(json_encode($results));
    });
});

$server->start();
```

### 数据库连接池

```php
<?php

declare(strict_types=1);

use kuiper\swoole\pool\DefaultConnectionPool;
use kuiper\swoole\pool\PoolConfig;
use kuiper\swoole\coroutine\Coroutine;

// 在协程环境中使用连接池
go(function () {
    $config = new PoolConfig([
        'min_connections' => 5,
        'max_connections' => 20,
        'connect_timeout' => 10.0,
        'wait_timeout' => 5.0,
    ]);

    $pool = new DefaultConnectionPool(
        'db-pool',
        function (int $connId) {
            return new PDO('mysql:host=localhost;dbname=test', 'user', 'password');
        },
        $config
    );

    // 并发执行多个查询
    for ($i = 0; $i < 10; $i++) {
        go(function () use ($pool, $i) {
            $conn = $pool->take();
            try {
                $stmt = $conn->prepare('SELECT * FROM users WHERE id = ?');
                $stmt->execute([$i]);
                $result = $stmt->fetch();
            } finally {
                $pool->release($conn);
            }
        });
    }
});
```

## 性能优势

### 协程 vs 传统多进程

```text
传统多进程模式:
- 进程创建: 慢 (毫秒级)
- 内存占用: 高 (每个进程独立内存空间)
- 上下文切换: 慢 (需要切换进程)
- 并发数: 低 (受系统限制)

协程模式:
- 协程创建: 快 (微秒级)
- 内存占用: 低 (共享进程内存)
- 上下文切换: 快 (用户态切换)
- 并发数: 高 (单进程数万协程)
```

### 连接池优势

```text
无连接池:
- 每次请求都创建新连接
- 连接创建开销大
- 数据库连接数难以控制
- 性能低下

有连接池:
- 连接复用，减少创建开销
- 控制最大连接数
- 自动管理连接生命周期
- 性能提升显著
```

## 环境要求

### 系统要求

- Linux / macOS / Windows (WSL)
- PHP 7.4+ 或 PHP 8.0+
- Swoole 5.0+ 扩展

### PHP 版本

```text
PHP 8.1+: 推荐使用，支持完整的类型系统
PHP 8.0+: 支持所有特性
PHP 7.4+: 基本支持
```

### Swoole 版本

```text
Swoole 5.0+: 推荐，包含最新的协程特性
Swoole 4.x: 支持，但缺少部分特性
```

## 最佳实践

### 1. 协程检测

```php
// ✅ 在使用协程特性前先检测
if (Coroutine::isEnabled()) {
    // 使用协程特性
    Coroutine::defer(function () {
        // 清理逻辑
    });
} else {
    // 使用传统方式
    register_shutdown_function(function () {
        // 清理逻辑
    });
}

// ❌ 不要假设协程环境可用
Coroutine::getCoroutineId(); // 可能在非协程环境中出错
```

### 2. 连接池配置

```php
// ✅ 合理配置连接池参数
$config = new PoolConfig([
    'min_connections' => 5,   // 最小连接数
    'max_connections' => 20,  // 最大连接数
    'connect_timeout' => 5.0, // 连接超时
    'wait_timeout' => 3.0,    // 等待超时
]);

// ❌ 避免过大的连接池
$config = new PoolConfig([
    'max_connections' => 10000, // 太大，可能耗尽数据库连接
]);
```

### 3. 资源清理

```php
// ✅ 使用 defer 自动清理
Coroutine::defer(function () use ($resource) {
    $resource->close();
});

// ❌ 不要忘记清理资源
$resource = openResource();
// 使用资源后忘记关闭
```

### 4. 错误处理

```php
// ✅ 正确处理连接池异常
try {
    $connection = $pool->take();
} catch (PoolTimeoutException $e) {
    // 处理超时
    logger()->warning('Connection pool timeout');
} catch (PoolClosedException $e) {
    // 处理连接池关闭
    logger()->error('Connection pool closed');
}

// ❌ 不要忽略异常
$connection = $pool->take(); // 可能抛出异常
```

## 文档导航

- [安装配置](installation.md) - Swoole 安装和配置
- [协程使用](coroutine.md) - 协程详细说明
- [连接池](connection-pool.md) - 连接池配置和管理
- [测试](testing.md) - Swoole 模块测试

## 更多资源

- [Swoole 官方文档](https://www.swoole.com/docs/)
- [Swoole GitHub](https://github.com/swoole/swoole-src)
- [协程编程指南](https://wiki.swoole.com/#/starter/coroutine)
- [Kuiper 框架文档](https://kuiper-framework.github.io/)
