# RPC 服务端

Kuiper RPC 服务端由 `RpcServer` 负责编解码与请求编排，`RpcServerRpcRequestHandler`
负责服务查找和方法调用，HTTP 接入由 `JsonRpcHttpRequestHandler` /
`JsonRpcHttpApplication` 提供。

## 1. 服务实现

```php
<?php
declare(strict_types=1);

namespace App\rpc;

use kuiper\rpc\attribute\RpcService;

#[RpcService(ns: 'demo', service: 'demo.DemoService', version: '1.0')]
class DemoServiceImpl
{
    public function hello(string $name): string
    {
        return 'Hello, '.$name.'!';
    }

    public function add(int $a, int $b): int
    {
        return $a + $b;
    }
}
```

`#[RpcService]` 参数：

| 参数 | 默认值 | 说明 |
|------|--------|------|
| `ns` | `''` | 服务命名空间 |
| `service` | `''` | 服务名，默认使用实现类 FQCN |
| `version` | `''` | 服务版本，注册时默认 `1.0` |
| `name` | `null` | 组件别名 |

`#[RpcService]` 继承自 `#[Component]`，因此实现类会被组件扫描发现；同时
`RpcServerConfiguration` 会把所有 `#[RpcService]` 组件注册到服务注册表。

### 标注在接口上

`#[RpcService]` 也可以标在接口/抽象类上。接口本身不可实例化，**接口上的注解只承载元数据**
（服务名、版本等），具体实现由容器绑定决定——给实现类标注 `#[Service]`（或 `#[Component]`），
容器会把实现别名到该接口，`RpcServerConfiguration` 再从容器解析出实现后注册：

```php
use kuiper\di\attribute\Service;
#[RpcService(service: 'demo.DemoService')]
interface DemoService
{
    public function hello(string $name): string;
}

#[Service]   // 实现类只需声明为组件，无需重复标注 #[RpcService]
class DemoServiceImpl implements DemoService { /* ... */ }
```

- 服务名/ns/version 以接口上的注解为准；`service` 为空时使用接口 FQCN
- 容器中必须有该接口的绑定（实现类上的 `#[Service]` 会自动把实现别名到接口），否则跳过
- 如果接口和实现类都标注了注解，按 ns + service + version 去重，只注册一次

这种方式下服务名只声明一处，适合 TARS 生成接口的场景。

## 2. 容器配置

```php
<?php
// src/container.php
return [
    'component_scan' => [
        'App\\rpc',
    ],
    'configuration' => [
        \kuiper\logger\LoggerConfiguration::class,
        \kuiper\rpc\RpcServerConfiguration::class,
    ],
];
```

`RpcServerConfiguration` 会注册：

- `ServiceRegistryInterface`（默认 `InMemoryServiceRegistry`）
- `RpcServerResponseFactoryInterface`（默认 `DefaultRpcServerResponseFactory`）
- `CodecRegistry`
- `RpcServer`
- `JsonRpcHttpRequestHandler`
- `JsonRpcHttpApplication`
- `MappedRequestHandler`（网页与 `/rpc` 共用入口的路由分发器）

服务端默认监听路径为 `/rpc`（可用环境变量 `RPC_SERVER_PATH` 覆盖）。

## 3. 通过配置注册服务

除了 `#[RpcService]`，也可以在 `application.rpc.server.services` 中显式注册。
适合一个实现注册多个服务名/别名的场景（注解不可重复，无法表达别名）：

```php
<?php
// src/config.php
return [
    'application' => [
        'rpc' => [
            'server' => [
                'services' => [
                    'demo.DemoService' => [
                        'class' => \App\rpc\DemoServiceImpl::class,
                        'ns' => 'demo',
                        'version' => '1.0',
                    ],
                    // 别名
                    'IpObj' => [
                        'class' => \App\rpc\DemoServiceImpl::class,
                    ],
                ],
            ],
        ],
    ],
];
```

支持的字段：

| 字段 | 说明 |
|------|------|
| `class` | 实现类，必填 |
| `implementation` | 实现类（可选，优先于 `class`） |
| `service` | 服务名，默认使用数组 key |
| `ns` | 命名空间，默认 `''` |
| `version` | 版本，默认 `1.0` |

## 4. HTTP 接入

### PSR-15 应用

`JsonRpcHttpApplication` 是一个通用 PSR-15 handler：

```php
<?php
// public/index.php
use kuiper\rpc\server\JsonRpcHttpApplication;
use Psr\Container\ContainerInterface;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return function (ContainerInterface $container) {
    return $container->get(JsonRpcHttpApplication::class);
};
```

行为：

| 请求 | 响应 |
|------|------|
| `GET /`、`/status.html`、`/health` | `200 ok` |
| `POST /`、`/rpc` 等 | 交给 JSON-RPC handler |
| 对 `/status.html`、`/health` 使用非 GET/HEAD | `405 Method Not Allowed` |
| 其它 | `404 Not Found` |

默认允许任意 `POST` 路径进入 RPC（兼容旧客户端）。如需限制：

```php
'application' => [
    'rpc' => [
        'server' => [
            'paths' => ['/', '/rpc'],
        ],
    ],
],
```

### 安全边界：挂载即暴露全部方法，认证非默认

::: warning 部署前必读
**`/rpc` 端点挂载后即暴露服务注册表里的全部 RPC 方法**，框架层面
**没有任何默认认证**——服务端中间件链默认只含 `AccessLog`（见
[中间件文档](/modules/rpc/middleware#内置服务端中间件)），
`AuthenticationMiddleware` 等认证中间件需要**显式挂载**。
:::

这意味着二选一（或组合）：

- **网关层认证**：把 `/rpc` 端点置于内网/服务网格内，由网关（APISIX、
  Istio 等）统一做认证与鉴权，kuiper 应用信任网关传递的身份；
- **应用层认证**：在 `application.rpc.server.middlewares` 里显式挂载
  `AuthenticationMiddleware`（JWT）或自定义认证中间件，
  配置方式见[中间件文档](/modules/rpc/middleware#内置服务端中间件)。

两点配套注意：

1. **未配置 secret 时拒绝所有请求**：挂载了 `AuthenticationMiddleware`
   但 `secret` 为空（如环境变量缺失）时，所有请求都会被拒绝
   （fail-closed），不会静默放行；
2. **路径收敛**：默认任意 `POST` 路径都会进入 JSON-RPC 处理
   （兼容旧客户端），生产建议通过 `application.rpc.server.paths`
   收敛到明确路径，避免网关按路径前缀做的访问控制被绕过
   （例如网关只拦截 `/rpc` 而应用对 `/foo` 的 POST 同样会执行 RPC 方法）。

### 健康检查路径与 `rpc_path` 的关系

`JsonRpcHttpApplication` 自身能响应三条健康检查路径：`/`、`/status.html`、
`/health`（`GET`/`HEAD` 返回 `200 ok`）。但**入口层的分发范围由
`application.http.rpc_path` 决定**：`kuiper\rpc\RpcServerConfiguration::createMappedRequestHandler()`
只把 **rpc_path 前缀内**的请求（默认 `/rpc`）分发给 `JsonRpcHttpApplication`，
其余请求走 fallback handler。

因此在纯 RPC 服务里（未装 `kuiper/web`，默认 `rpc_path=/rpc`）：

| 请求 | 结果 |
|------|------|
| `POST /rpc` | 正常进入 JSON-RPC |
| `GET /health` / `GET /status.html` | **404**——不在 `/rpc` 前缀内，请求到不了 `JsonRpcHttpApplication` |

需要健康检查时，二选一：

- 把 rpc_path 改成 `/`（`application.http.rpc_path` = `/`）：所有路径都进入
  `JsonRpcHttpApplication`，`/health` 与 `/rpc` 同时可用；
- 或者让探针指向 rpc_path 前缀内的路径（如 `/rpc/health` 并不存在时，改用
  应用自己挂在 web 层或其它前缀下的健康检查端点）。

::: tip web + RPC 共存时的归属
装了 `kuiper/web` 的应用里，`/health` 这类 GET 请求按前缀规则落到 **web 层**
——web 没有对应路由就返回 web 的 404。`HEALTH_PATHS` 只在
`JsonRpcHttpApplication` **本身作为入口 handler**（纯 RPC 服务）时生效：
框架无法区分「web 应用想自己处理 health」与「web 未处理 health」，
默认抢占会覆盖用户自定义的健康检查路由（甚至让故意返回 503 的就绪探针
被 200 ok 掩盖）。web 应用请用 web 自己的健康检查
（`WEB_HEALTH_CHECK_ENABLED`）或自定义路由。
:::

#### 已知缺陷：swoole 模式下 `POST /rpc` 全 404 {#swoole-rpc-404}

::: warning
`SERVER_MODE=swoole` 时，runtime 在 worker 启动时重建容器并重新解析入口
handler（`kuiper\runtime\Runtime::createApplicationFactory()`），该过程**优先
取容器里注册的 `RequestHandlerInterface` 条目**，可能绕过入口的
`MappedRequestHandler`（负责按 rpc_path 分发）——表现为**所有 `POST /rpc`
请求 404**，而 `php -S` / php-fpm / FrankenPHP 模式不受影响。

该逻辑自 v0.9.0 起即存在（`v0.9.0` / `v0.9.3` / `0.9.4-RC3` 的
`Runtime::createApplicationFactory()` 相同），**不是 0.9.4 引入的回归**；
但 v0.9.4 是第一个被下游在 swoole 模式下实测暴露的版本。

- **状态**：v0.9 系列（含 0.9.4-RC3）均存在，修复在 **v0.9.4 正式版**合入
  （分支 `fix/swoole-worker-rpc-404`，提交 `b593263c`——worker 重建优先取入口
  `MappedRequestHandler`）；
- **规避**：升级到含修复的正式版；在此之前，纯 RPC 服务可临时把
  `application.http.rpc_path` 设为 `/`，或改用非 swoole 运行模式
  （`SERVER_MODE=php` / `frankenphp`）；
- **自查**：swoole 模式下部署后立刻 `curl -X POST http://<host>:<port>/rpc`
  一次，确认不是 404。

详见 [Swoole 集成文档的已知缺陷条目](./swoole-integration#已知缺陷-swoole-模式下-post-rpc-全-404-v0-9-系列-含-0-9-4-rc3)。
:::

### 手动注册路由（Slim 等）

如果使用自定义 PSR-15 路由，可以只取 `JsonRpcHttpRequestHandler`：

```php
$app->post('/rpc', [$container->get(JsonRpcHttpRequestHandler::class), 'handle']);
```

### web + RPC 共存时的路由与健康检查

入口返回 `$container->get(MappedRequestHandler::class)` 时，路由规则是：

- `application.http.rpc_path`（默认 `/rpc`）前缀的请求交给 `JsonRpcHttpApplication`；
- 其余请求落到 web handler（Slim 应用）兜底。

注意：上表里的健康检查路径（`/`、`/status.html`、`/health`）只在
`JsonRpcHttpApplication` **本身作为入口 handler**（纯 RPC 服务）时生效。
web + RPC 共存时这些 GET 请求按前缀规则落到 web 层——如果 web 层没有对应
路由或健康检查中间件，会返回 web 的 404，而不是 RPC 的健康响应。

纯 RPC 服务的两个可选方案：

1. 入口直接返回 `JsonRpcHttpApplication`（见上文），健康检查路径全部可达；
2. 入口返回 `MappedRequestHandler` 时把 `application.http.rpc_path` 配成 `/`，
   所有请求进入 `JsonRpcHttpApplication`（web 路由同时失效，适合确实没有
   web 页面的服务）。

web + RPC 共存且需要 HTTP 健康检查时，用 web 层的能力：
`WEB_HEALTH_CHECK_ENABLED=true`（默认响应 `/status.html`，路径可经
`application.web.middleware` 自定义），或在 web 路由里自行实现。
框架不在 `MappedRequestHandler` 里把健康路径抢占给 RPC 分支——那样会
覆盖 web 应用自定义的健康检查路由与响应内容。

### RPC 请求的访问日志

`POST /rpc` 的 JSON-RPC 请求会写入 web 的访问日志
（`application.web.log_file`，默认 `{application.logging.path}/access.log`），
与 web 请求同一个文件、同一种 CLF 格式，请求行里的路径天然区分：

```text
127.0.0.1 - - [03/Dec/2026:03:07:25 +0000] "POST 127.0.0.1:9801/rpc HTTP/1.1" 200 89 "" "" "-" rt=0.49 {"query":""} {"pid":1072023}
```

- 开关：`application.web.access_log_include_rpc`（环境变量
  `WEB_ACCESS_LOG_INCLUDE_RPC`，默认 `true`）；关闭后 access.log 只记 web 请求；
- 总开关：`application.web.access_log_enabled` 关闭时，web 与 RPC 请求都不记录；
- 只记录真正进入 JSON-RPC 处理的 `POST` 请求；RPC 端点自身的 404 / 405
  （方法不对、路径不在 `paths` 内）不记录；
- **RPC 的成败不在 HTTP 层**：JSON-RPC 业务错误仍返回 HTTP 200，业务成败由
  下面的 RPC 语义层访问日志记录。

详见 [web 中间件文档的访问日志章节](../web/middleware#accesslog-访问日志中间件)。

### RPC 语义层访问日志（业务成败）

传输层 access.log 回答「请求到没到、HTTP 状态是什么」，回答不了「这次调用
业务上成没成」——JSON-RPC 业务错误在 HTTP 层仍是 200。RPC 语义层访问日志
（中间件 `kuiper\rpc\server\middleware\AccessLog`）**默认启用**，挂在服务端
中间件链最外层，每次 RPC 调用写一行到**专用通道** `rpc-access.log`
（HTTP 与 TCP 共用同一条处理链，TCP 调用同样被记录）：

```text
rpc server request {"service":"EchoService","method":"hello","total_duration_ms":0.35,"success":true} {"pid":1234567}
rpc server request {"service":"EchoService","method":"missing","total_duration_ms":0.11,"success":false,"error_type":"JsonRpcServerException","error":"Method EchoService::missing() does not exist","error_code":-32601} {"pid":1234567}
rpc server request {"service":"EchoService","method":"boom","total_duration_ms":1.2,"success":false,"error_type":"RuntimeException","error":"service exploded","error_code":-32603} {"pid":1234567}
```

#### 字段

| 字段 | 含义 | 出现条件 |
|---|---|---|
| `service` | 服务名（ServiceLocator） | 恒有 |
| `method` | 方法名 | 恒有 |
| `total_duration_ms` | 服务端处理总耗时（毫秒，含中间件链） | 恒有 |
| `success` | 业务成败：`true` 成功；`false` 业务失败或异常 | 恒有 |
| `error_type` | 失败原因类型（异常类短名，取根因） | 仅失败 |
| `error` | 失败原因描述（异常 message） | 仅失败 |
| `error_code` | JSON-RPC 错误码（如 -32601 方法不存在、-32603 内部错误） | 仅协议级失败 |

三类结局的区分：`success:true` 成功；`success:false` + `error_type` 为业务
异常类 = 业务失败；`success:false` + error 级别（message `rpc server request
failed`）= 异常未被中间件转换、穿出中间件链（如限流、鉴权中间件抛出）。

#### 配置

| 配置项 | 环境变量 | 默认值 | 说明 |
|---|---|---|---|
| `application.rpc.access_log_enabled` | `RPC_ACCESS_LOG_ENABLED` | `true` | 语义层总开关，关闭后不挂载中间件、不写 rpc-access.log |
| `application.rpc.access_log_file` | `RPC_ACCESS_LOG_FILE` | `{application.logging.path}/rpc-access.log` | 专用日志文件 |
| `application.rpc.log_sample_rate` | `RPC_LOG_SAMPLE_RATE` | `1.0` | 采样率，取值 [0, 1]；**只采样成功请求** |

配置里显式挂载 `AccessLog`（`application.rpc.server.middlewares`）时不重复
挂载，仍只记一行；自定义采样率/过滤回调时可按
[服务端中间件](./middleware#内置服务端中间件)的方式手动挂载。

#### 高流量服务的收敛建议

- 传输层与语义层各自独立开关/采样，按需组合：
  - 只看业务成败：关传输层 `application.web.access_log_include_rpc`，
    保留语义层；
  - 只看请求到达：关语义层 `RPC_ACCESS_LOG_ENABLED=false`，保留传输层；
- 高 QPS 下用 `application.rpc.log_sample_rate` 采样成功请求（如 `0.1`），
  **失败请求始终记录**，采样不会丢掉业务失败的告警信号（与传输层采样不同）；
- 关停语义层后，业务失败只能从传输层 200 里间接推断，监控应改用 metrics/otel。

### FrankenPHP

```text
{
    admin off
    frankenphp {
        worker {
            file ./public/index.php
            num 4
        }
    }
    order php_server before file_server
}

:8080 {
    root * ./public
    encode zstd br gzip
    php_server
}
```

FrankenPHP 不需要 Swoole 扩展。

## 5. 错误码

`JsonRpcErrorCode` 定义标准错误码：

| 场景 | 错误码 |
|------|--------|
| JSON 解析失败 | `-32700 Parse error` |
| 请求结构非法 | `-32600 Invalid request` |
| 服务/方法不存在 | `-32601 Method not found` |
| 参数缺失/类型错误 | `-32602 Invalid params` |
| 服务内部异常 | `-32603 Internal error` |

服务端内部使用 `JsonRpcServerException` 携带错误码；业务异常在
`TarsHttpJsonRpcCodec` 下仍保留业务错误码（如 `1011400`）。

## 6. 参数校验

`RpcArgumentValidator` 在调用方法前校验：

- 位置参数与命名参数
- 必填参数缺失
- 显式 `null` 与可空参数
- `union` / `intersection` 类型
- `mixed`、`iterable`、`callable`
- enum
- variadic
- 引用参数按 TARS out 参数处理：由服务端回填、调用方无需传值，校验时跳过（不拒绝）
- 拒绝未知命名参数和多余位置参数

校验失败返回 `-32602 Invalid params`。

> 推荐服务方法使用明确类型；`mixed`/`callable` 参数会降低接口安全性。

## 7. 方法暴露白名单

`Service::fromObject()` 决定哪些方法可以被 RPC 调用：

1. 如果服务实现了业务接口，只暴露该接口声明的方法
2. 排除 `Psr\*` 接口、PHP 内置接口、`LoggerAwareInterface` 等基础设施接口
3. 没有业务接口时，回退到 public 实例方法，并过滤：
   - 静态方法
   - 魔术方法（`__*`）
   - 基础设施方法（如 `setLogger`）

例如：

```php
class DemoServiceImpl implements DemoServiceInterface, LoggerAwareInterface
{
    public function hello(string $name): string { ... }
    public function internal(): void { ... }      // 不在接口中，不会暴露
    public function setLogger(LoggerInterface $logger): void { ... } // 不会暴露
}
```

调用未暴露方法返回 `-32601 Method not found`。

## 8. 服务注册表

`InMemoryServiceRegistry` 支持：

```php
$registry->register('demo.DemoService', $service);          // 按 name 注册
$registry->registerService($locator, $service);             // 精确 name+ns+version
$registry->getService($locator);                            // 精确匹配优先，回退 name
$registry->getServices();                                   // 按对象身份去重
$registry->deregister('demo.DemoService');
```

`getServices()` 用于 OpenRPC 文档生成等场景，同一对象注册多个别名时只返回一次。

## 9. 服务端中间件

配置：

```php
'application' => [
    'rpc' => [
        'server' => [
            'middlewares' => [
                \App\rpc\middleware\LoggingMiddleware::class,
            ],
        ],
    ],
],
```

中间件实现共享接口：

```php
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;

class LoggingMiddleware implements MiddlewareInterface
{
    public function process(
        RpcRequestInterface $request,
        RpcRequestHandlerInterface $handler
    ): RpcResponseInterface {
        // before
        $response = $handler->handle($request);
        // after
        return $response;
    }
}
```

服务端中间件在 `RpcServerRpcRequestHandler::handle()` 中构建；**业务异常不会穿过中间件**——
`handle()` 在中间件链外层捕获一切异常并转为错误响应（默认 `-32603`），中间件看到的是
带 error 的响应对象。协议级错误（服务不存在、方法不存在、参数校验失败）同样在此转为
`-32600`/`-32602` 错误响应。

框架内置了访问日志、异常转换、JWT 认证、令牌桶限流、敏感字段脱敏五个服务端中间件，
用法与配置示例见 [RPC 中间件](/modules/rpc/middleware#内置服务端中间件)。

## 10. 手动组装 RpcServer

不使用 `RpcServerConfiguration` 时：

```php
$registry = new InMemoryServiceRegistry();
$registry->registerService(
    new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'),
    new DemoServiceImpl()
);

$handler = new RpcServerRpcRequestHandler(
    $registry,
    new DefaultRpcServerResponseFactory()
);

$rpcServer = new RpcServer(
    new CodecRegistry([new HttpJsonRpcCodec()]),
    $handler
);

$httpHandler = new JsonRpcHttpRequestHandler(
    $rpcServer,
    new Psr17Factory()
);
```

## 11. v0.8 客户端兼容

旧版 kuiper v0.8 客户端的响应格式与 v0.9 不同：

- `result` 直接返回业务对象，不包一层数组
- `error.code` 使用业务错误码
- 请求/响应回显 `@extended`

设置：

```php
'application' => [
    'rpc' => [
        'server' => [
            'codec' => 'tars',
        ],
    ],
],
```

`TarsHttpJsonRpcCodec` 会：

- 解包 `[result]` 为原始结果
- 保留 `error.code`
- 回显 `@extended`

## 12. TCP 服务端

`RpcServer` 支持 `TcpTransportRequest` / `TcpJsonRpcCodec`，但 RPC 模块没有内置
TCP 监听器。需要自行从 socket 读取请求、构造 `TcpTransportRequest`，再把
`RpcServer::handle()` 的结果写回连接。
