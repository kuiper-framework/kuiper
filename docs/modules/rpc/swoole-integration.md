# Swoole 集成

RPC 模块的 Swoole 集成主要面向 **TCP 传输** 和 **协程连接池**。

> 使用 FrankenPHP 提供 HTTP JSON-RPC 服务时，**不需要 Swoole 扩展**。
> Swoole 只在使用 Swoole TCP 传输器、协程连接池等能力时需要。

## 1. Swoole 传输器

### SwooleTcpTransporter

```php
use kuiper\rpc\transporter\Endpoint;
use kuiper\rpc\transporter\SwooleTcpTransporter;

$transporter = new SwooleTcpTransporter(
    Endpoint::fromAddress('127.0.0.1:9000')
);
```

- 需要 `ext-swoole`
- 使用 `Swoole\Coroutine\Socket`
- 直接 `send()` / `recv()`
- 不添加长度前缀，服务端需要自行约定分帧方式

### SwooleCoroutineTcpTransporter

```php
use kuiper\rpc\transporter\SwooleCoroutineTcpTransporter;

$transporter = new SwooleCoroutineTcpTransporter(
    Endpoint::fromAddress('127.0.0.1:9000')
);
```

当前实现与 `SwooleTcpTransporter` 相同，保留用于兼容不同命名/使用习惯。

## 2. 协程连接池

```php
use kuiper\swoole\pool\PoolConfig;
use kuiper\swoole\pool\PoolFactory;
use kuiper\rpc\transporter\PooledTransporter;
use kuiper\rpc\transporter\SwooleTcpTransporter;

$poolFactory = new PoolFactory(true, [
    'demo.DemoService' => new PoolConfig([
        'min_connections' => 1,
        'max_connections' => 20,
    ]),
]);

$pool = $poolFactory->create('demo.DemoService', function ($id, &$connection) use ($endpoint) {
    $connection = new \Swoole\Coroutine\Socket($endpoint->getHost(), $endpoint->getPort());

    return $connection;
});

$transporter = new PooledTransporter(
    $pool,
    new SwooleTcpTransporter($endpoint)
);
```

- `PoolFactory(true)` 使用 `DefaultConnectionPool`
- 非协程环境使用 `PoolFactory(false)` → `SingleConnectionPool`

## 3. 协程上下文

框架内部使用：

```php
\kuiper\swoole\coroutine\Coroutine::isEnabled();
```

判断当前是否处于 Swoole 协程环境。

无 Swoole 时：

- `Coroutine::isEnabled()` 返回 `false`
- `getContext()` 回退到进程内 `ArrayObject`
- `CircuitBreaker` 不使用协程锁
- `ServerRequestHolder` 使用进程内上下文

这些回退使 FrankenPHP/php-fpm 环境可以直接运行，无需安装 Swoole。

## 4. 连接代理生成器

`kuiper\swoole\pool\ConnectionProxyGenerator` 可以为连接类生成代理，
让连接通过连接池获取：

```php
use kuiper\swoole\pool\ConnectionProxyGenerator;

$client = ConnectionProxyGenerator::create(
    $poolFactory,
    \GuzzleHttp\ClientInterface::class,
    static fn () => new \GuzzleHttp\Client()
);
```

`kuiper\http\client\HttpClientConfiguration` 和 `kuiper\cache\CacheConfiguration`
内部会使用它创建带连接池的 HTTP/Redis 客户端。

代理方法签名中的 `self` / `parent` 参数与返回类型会统一解析为**声明该方法的类的 FQCN**（`parent` 解析为其父类 FQCN）：代理类是源类的子类，若照抄 `self`，参数类型相对父类被收窄会直接 fatal，返回类型则会声明成代理类而实际返回被代理实例、运行期 `TypeError`。`static` 保持原样（PHP 禁止子类把父类的 `static` 返回类型收窄），可空性同样保留（`?static` 合法）。PHP 8.6 起编译器会把反射到的 `self` 解包成具体类名（8.2/8.4 反射仍返回字符串 `"self"`），生成器统一按声明类解析，保证各 PHP 版本生成的代理签名一致。

::: warning 不可代理的目标类
代理类无条件继承目标类并自带构造 / 析构函数，因此 `final` 类、抽象类、
含 `final` public 方法、`final` 构造函数或 `final` 析构函数的目标类会在
**生成期**抛 `InvalidArgumentException`（`ConnectionProxyGenerator::create()` /
`generateProxyClass()`），不会产出一个 require 时编译期致命错误的坏代理。
完整说明见[连接池文档的「连接代理」一节](/modules/swoole/connection-pool#连接代理-connectionproxygenerator)。
:::

## 5. 手动组装 RPC 客户端

```php
use kuiper\rpc\client\DefaultRpcRequestHandler;
use kuiper\rpc\client\ProxyGenerator;
use kuiper\rpc\client\RpcExecutorFactory;
use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\codec\TcpJsonRpcCodec;

$handler = new DefaultRpcRequestHandler(
    $transporter,
    new CodecRegistry([new TcpJsonRpcCodec()])
);

$executorFactory = new RpcExecutorFactory($handler, [
    new \kuiper\rpc\client\middleware\AccessLog(),
    new \kuiper\rpc\client\middleware\Retry(maxAttempts: 2),
]);

$generated = (new ProxyGenerator($executorFactory))
    ->generate(DemoService::class);
$generated->eval();

$service = new ($generated->getClassName())($executorFactory);
```

## 6. 服务端

`kuiper\runtime\SwooleHttpRunner` 提供了基于 `Swoole\Http\Server` 的 PSR-15 运行时，
通过环境变量 `SERVER_MODE=swoole` 启用，入口仍然是项目的 `public/index.php`：

```bash
SERVER_MODE=swoole SWOOLE_WORKER_NUM=4 SWOOLE_PORT=8080 php public/index.php
```

| 环境变量 | 默认值 | 说明 |
|----------|--------|------|
| `SWOOLE_HOST` | `0.0.0.0` | 监听地址 |
| `SWOOLE_PORT` | `8080` | 监听端口 |
| `SWOOLE_WORKER_NUM` | `4` | worker 进程数 |
| `SWOOLE_ENABLE_COROUTINE` | `true` | 请求回调是否运行在协程中（默认开启：协程客户端在非协程 worker 中执行 IO 会永久挂起） |
| `SWOOLE_MAX_REQUEST` | `0` | 单 worker 请求上限，`0` 不限制 |
| `SWOOLE_LOG_LEVEL` | `4` | Swoole 日志等级 |

`SERVER_MODE` 可选值：

| 值 | 运行时 |
|----|--------|
| `php` / 未设置 | `Psr15Runner`（php -S / php-fpm） |
| `frankenphp` | `FrankenPhpWorkerRunner`（worker 模式也会自动识别） |
| `swoole` | `SwooleHttpRunner` |

实现要点：

- 每个 worker 在 `onWorkerStart` 时**重新构建容器**，避免 fork 后多个 worker
  共享主进程的 Redis / HTTP 连接，导致协议错乱。
- Swoole 请求会转换成 PSR-7 `ServerRequest`，交给 `JsonRpcHttpApplication` 处理，
  响应再写回 `Swoole\Http\Response`。
- 未安装 `ext-swoole` 时会抛出明确异常；`SERVER_MODE=frankenphp` 在非 worker 环境
  同样会报错，避免误判。

如不使用 runtime，也可以手动在 Swoole Server 中桥接：

1. 从 Swoole 请求构造 `HttpTransportRequest` 或 `TcpTransportRequest`
2. 调用 `RpcServer::handle()`
3. 把 `TransportResponse` 写回 Swoole 响应

## 7. 兼容性提示

- 不同 Swoole 大版本对协程 API 有差异；升级 Swoole 前建议做回归测试。
- 某些旧版 kuiper v0.8 + Swoole 代码在 Swoole 6.x 下可能出现兼容问题；
  v0.9 的 RPC 客户端默认不依赖 Swoole。
- 使用 `SwooleTcpTransporter` 时，服务端必须使用一致的分帧协议。

### 已知缺陷：swoole 模式下 `POST /rpc` 全 404（v0.9 系列，含 0.9.4-RC3）

swoole 模式下，runtime 在每个 worker 的 `onWorkerStart` 重建容器时
（`kuiper\runtime\Runtime::createApplicationFactory()`）优先取容器注册的
`RequestHandlerInterface` 条目，可能绕过入口的 `MappedRequestHandler`
（负责按 `application.http.rpc_path` 分发）——**所有 `POST /rpc` 请求 404**。
`php -S` / php-fpm / FrankenPHP 模式不受影响（它们的入口解析不经过这条路径）。

该逻辑自 v0.9.0 起即存在，**不是 0.9.4 引入的回归**；v0.9.4-RC3 是第一个
被下游在 swoole 模式下实测暴露的版本。

- **状态**：v0.9 系列（含 0.9.4-RC3）均存在；修复在 **v0.9.4 正式版**合入
  （分支 `fix/swoole-worker-rpc-404`，提交 `b593263c`）；
- **规避**：升级到含修复的正式版；此前可临时改用 `SERVER_MODE=php` /
  `frankenphp`，或把 `application.http.rpc_path` 设为 `/`；
- **健康检查同样受入口分发影响**：`JsonRpcHttpApplication` 内置的
  `/health` / `/status.html` 响应只对 rpc_path 前缀内的请求可达（纯 RPC
  服务默认前缀 `/rpc`，`GET /health` 必 404）——设 `rpc_path=/` 可让
  `/health` 与 `/rpc` 同时可用，见
  [服务端文档](./server#健康检查路径与-rpc-path-的关系)。
