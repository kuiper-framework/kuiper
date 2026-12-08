# RPC 配置参考

RPC 模块分为客户端配置和服务端配置。

## 1. 容器配置

```php
<?php
// src/container.php
return [
    'component_scan' => [
        'App\\rpc',
    ],
    'configuration' => [
        \kuiper\rpc\RpcClientConfiguration::class,
        \kuiper\rpc\RpcServerConfiguration::class,
    ],
];
```

- 客户端需要 `SerializerConfiguration`、`ReflectionConfiguration`（`RpcClientConfiguration` 已声明依赖）
- 服务端需要日志（可选，但推荐）
- `#[RpcClient]` 接口和 `#[RpcService]` 实现类必须在 `component_scan` 命名空间内

## 2. 客户端配置

`host` / `port` 可以完全不配——未配置 host 时以客户端的服务命名空间（ns）作为
主机名（[零配置寻址](#零配置寻址-ns-作为主机名)），端口默认 `8000`。
下面是显式配置的写法：

```php
<?php
// src/config.php
return [
    'application' => [
        'rpc' => [
            'default' => [
                'protocol' => 'http',
                'serialization' => 'jsonrpc',
                'host' => '127.0.0.1',
                'port' => 8080,
                'path' => '/rpc',
                'tls' => false,
            ],
            'services' => [
                [
                    'ns' => 'demo',
                    'service' => 'demo.DemoService',
                    'version' => '1.0',
                    'host' => '10.0.0.10',
                    'port' => 8080,
                    'path' => '/rpc',
                ],
            ],
        ],
    ],
];
```

### 默认配置项

| 配置 | 默认值 | 说明 |
|------|--------|------|
| `protocol` | `http` | 目前只支持 `http` |
| `serialization` | `tars` | 序列化方式：`tars`（与 kuiper v0.8 服务协议一致）/ `jsonrpc`（严格 JSON-RPC 2.0） |
| `host` | 未配置（**按 ns 寻址**） | 服务地址；未配置时以客户端的服务命名空间（ns）作为主机名，见[零配置寻址](#零配置寻址-ns-作为主机名) |
| `port` | `8000` | 服务端口（与 v0.8 时代的 `JSONRPC_DEFAULT_PORT` 一致） |
| `path` | `/rpc` | JSON-RPC 路径 |
| `tls` | `false` | 是否使用 HTTPS |
| `timeout` | 未设置（不超时） | 单次请求总超时（秒）；不配置时沿用 Guzzle 默认，生产环境务必显式配置 |
| `connect_timeout` | 未设置（不超时） | 建立连接的超时（秒），建议 1–3 秒 |
| `middlewares` | `[]` | 客户端中间件类名列表（数组第一个最外层） |
| `service_discovery` | 见下 | 服务发现配置，默认关闭 |

> 超时与重试的配合关系、最坏耗时估算见[客户端最佳实践](/modules/rpc/best-practices#3-超时必须显式配置)。

### 零配置寻址（ns 作为主机名）

客户端接口只写 `#[RpcClient(ns: 'winwin-corp')]`、而 `application.rpc` 里**没有**
为它配置 `host` 时，框架用**服务命名空间（ns）本身作为主机名**发起调用——
上面的客户端不需要任何地址配置，请求会发往 `http://winwin-corp:8000/rpc`。

这与 kuiper v0.8 的行为一致：v0.8 由 `NamespaceAsHost` 中间件在请求 URI 的 host
为空时用 namespace 补齐，端口取 `JSONRPC_DEFAULT_PORT`（默认 8000）。
ns 既是协议命名空间，也是 k8s headless Service 的名字——Service 的 A 记录把
`winwin-corp` 解析到服务 pod IP，因此「协议命名空间」同时就是「网络主机名」，
调用方无需知道任何 IP 或端口。

::: tip 只在什么都没配的时候生效
显式配置的 host / endpoint **永远优先**，已显式配置的服务行为不变。
完整优先级（上覆盖下）：

```text
环境变量 RPC_{NS}_{SERVICE}__HOST / __ENDPOINT
  > #[RpcClient(endpoint: '...')]（attribute 上的地址）
    > application.rpc.services[] 匹配项的 host
      > application.rpc.default.host
        > 都没配 → 以 ns 为主机名（接口没写 ns 时回退 localhost）
```

端口同理：未配置时默认 `8000`，可用 `application.rpc.default.port`、
`application.rpc.services[].port` 或 `RPC_{NS}_{SERVICE}__PORT` 覆盖。
:::

显式覆盖示例：

```php
// 固定所有客户端的地址
'application' => ['rpc' => ['default' => ['host' => 'rpc-gateway', 'port' => 8080]]],

// 只固定某个服务
'application' => ['rpc' => ['services' => [[
    'ns' => 'winwin-corp', 'service' => 'CorpObj', 'version' => '',
    'host' => '10.0.0.10', 'port' => 8080,
]]]],
```

```bash
# 环境变量覆盖单个服务（最高优先级）
export RPC_WINWIN_CORP_CORPOBJ__HOST=10.0.0.10
export RPC_WINWIN_CORP_CORPOBJ__PORT=8080
```

::: warning 适用范围与例外
- 零配置寻址只作用于 HTTP 协议（v0.9 客户端的 `protocol` 只允许 `http`）；
  TCP 客户端仍需显式配置 `host` / `port`。
- 启用服务发现（`service_discovery.enabled=true`）时，服务发现给出的地址优先，
  ns 兜底不生效。
:::

`service_discovery` 支持：

| 字段 | 默认值 | 说明 |
|------|--------|------|
| `enabled` | `false` | 是否启用；开启后自动把 `ServiceDiscovery` 中间件挂在链首 |
| `type` | `static` | resolver 类型：`static`（静态地址表）/ `dns`（DNS 解析） |
| `load_balance` | `round_robin` | 负载均衡策略：`round_robin` / `random` |
| `services` | `[]` | 静态地址表（`type=static`）：键为 `{namespace}:{name}:{version}` 或服务名，值为地址列表 |
| `hostname_template` | `{namespace}-{server}` | DNS 主机名模板（`type=dns`），支持 `{namespace}`/`{name}`/`{version}`/`{app}`/`{server}` |
| `protocol` | `tcp` | DNS 解析出端点的协议（`type=dns`） |
| `query_prefix` | `''` | DNS 查询前缀，SRV 记录常用（`type=dns`） |

对应环境变量：`RPC_SERVICE_DISCOVERY_ENABLED`、`RPC_SERVICE_DISCOVERY_TYPE`、
`RPC_SERVICE_DISCOVERY_LOAD_BALANCE`。

### 服务级配置

`application.rpc.services` 是数组，每项支持：

| 字段 | 说明 |
|------|------|
| `ns` | 命名空间，必须匹配 |
| `service` | 服务名，必须匹配 |
| `version` | 版本；空值表示通配，精确版本优先 |
| `protocol` | 覆盖默认协议（当前仅支持 `http`，配其他值会抛 `Unsupported RPC protocol`） |
| `host` | 覆盖默认 host |
| `port` | 覆盖默认 port |
| `path` | 覆盖默认 path |
| `tls` | 覆盖默认 tls |
| `timeout` | 覆盖默认单次请求总超时（秒） |
| `connect_timeout` | 覆盖默认建连超时（秒） |

### 环境变量覆盖

格式：

```text
RPC_{NS}_{SERVICE}__{KEY}
```

规则：

- 字母转大写
- `.`、`\`、`-` 替换为 `_`
- KEY 为配置项名，如 `HOST`、`PORT`

示例：

```bash
export RPC_DEMO_DEMOSERVICE__HOST=10.0.0.10
export RPC_DEMO_DEMOSERVICE__PORT=8080
export RPC_DEMO_DEMOSERVICE__TLS=true
export RPC_DEMO_DEMOSERVICE__TIMEOUT=10
export RPC_DEMO_DEMOSERVICE__CONNECT_TIMEOUT=2
```

## 3. 服务端配置

```php
<?php
return [
    'application' => [
        'rpc' => [
            'server' => [
                // 默认 tars（与 v0.8 协议一致）；改为 'default' 会切到严格 JSON-RPC 2.0
                'codec' => 'tars',
                'paths' => ['/', '/rpc'],
                'services' => [
                    'demo.DemoService' => [
                        'class' => \App\rpc\DemoServiceImpl::class,
                        'ns' => 'demo',
                        'version' => '1.0',
                    ],
                ],
                'middlewares' => [
                    \App\rpc\middleware\LoggingMiddleware::class,
                ],
            ],
        ],
    ],
];
```

### 服务端配置项

| 配置 | 默认值 | 说明 |
|------|--------|------|
| `codec` | `tars` | `tars`（TARS 报文，与 kuiper v0.8 服务协议一致）、`default`（严格 JSON-RPC 2.0） |
| `paths` | `null` | 允许 POST 的路径；`null` 表示任意 POST 路径 |
| `services` | `[]` | 配置方式注册的服务 |
| `middlewares` | `[]` | 服务端中间件类名列表 |

::: tip 中间件配置键：`middlewares` 与旧的 `middleware`
服务端中间件列表的配置键统一为复数 `middlewares`（与客户端 `middlewares` 保持一致）。
代码优先读取 `application.rpc.server.middlewares`；只有在该键未配置（取值为 `null`）时，
才回退读取旧的单数键 `application.rpc.server.middleware`。

单数键仍可正常工作，属于兼容回退路径，但已不推荐使用，且计划在下个大版本移除。
新配置请统一写 `middlewares`。当两个键同时存在时，以 `middlewares` 为准
（显式写成 `'middlewares' => []` 也会覆盖单数键）。

开启 OTel 埋点时，框架自动挂载的跟踪中间件同样写入 `middlewares` 键；
此时若旧的单数键仍有内容，框架会先把它迁移到复数键再挂载，不会被覆盖丢失。
:::

`services` 每项支持：

| 字段 | 说明 |
|------|------|
| `class` | 实现类，必填 |
| `implementation` | 实现类，优先于 `class` |
| `service` | 服务名，默认使用数组 key |
| `ns` | 命名空间，默认 `''` |
| `version` | 版本，默认 `1.0` |

### 环境变量

| 环境变量 | 说明 |
|----------|------|
| `RPC_SERVER_CODEC` | 服务端 codec，默认 `tars`（v0.8 兼容，无需配置）；`default` 表示严格 JSON-RPC 2.0 |
| `RPC_SERVER_PATH` | 兼容字段，设置 `application.rpc.server.path` |
| `RPC_SERVER_ERROR_DATA_ENCODING` | 错误响应 `error.data` 编码，默认 `json`（v0.9 行为）；`php-serialize` 恢复 v0.8 的 `base64(php-serialize)`，让 v0.8 客户端重建原始异常 |
| `RPC_SERVER_ERROR_HTTP_STATUS` | 错误响应 HTTP 状态码，默认 `200`（v0.9 行为）；`v08` 恢复 v0.8 语义（请求非法 400、业务异常 500），适配现有 5xx 告警规则 |

> 错误编码与状态码只在 `codec=tars` 时生效；两项均**默认关闭兼容模式**，
> 不配置环境变量即与 v0.9 现状一致。详见[编解码](codec) 的
> `TarsHttpJsonRpcCodec` 一节。

> `JsonRpcHttpApplication` 的 POST 路径限制使用 `paths`，而不是 `path`。

::: danger 不要在有 v0.8 客户端时把 codec 改成 json
`codec=json`（`RPC_SERVER_CODEC=default`）只输出严格 JSON-RPC 2.0 形态，
**不能与 v0.8 客户端兼容**：v0.8 客户端请求带 `@extended`，服务端按严格 JSON-RPC
返回单值/非数组形态的 `result`，客户端代理取不到字段就会落默认值——
**不报错、HTTP 与 RPC 都成功，但业务字段全空**（这是最难察觉的失败模式）。

滚动升级期请保持默认 `tars`；待所有客户端都升到 v0.9 及以上、且确认无 v0.8
客户端后再切换。切换后若服务端日志出现
「检测到 v0.8 客户端特征（请求带 @extended）但服务端 codec=json」的 warning，
说明仍有版本不匹配的对端——该告警只提示、不阻断（同一进程只记一次），
看到就应改回 `tars` 或升级对端客户端。详见
[v0.9.4 迁移说明的 M41](/guide/migration-v0.9.4#m41)。
:::

## 4. 完整示例

```php
<?php
// src/config.php
use function kuiper\helper\env;

return [
    'application' => [
        'logging' => [
            'path' => dirname(__DIR__).'/logs',
        ],
        'rpc' => [
            'default' => [
                'protocol' => 'http',
                'host' => env('RPC_HOST', '127.0.0.1'),
                'port' => (int) env('RPC_PORT', '8080'),
                'path' => env('RPC_PATH', '/rpc'),
            ],
            'services' => [
                [
                    'ns' => 'demo',
                    'service' => 'demo.DemoService',
                    'version' => '1.0',
                    'host' => env('DEMO_RPC_HOST', '127.0.0.1'),
                ],
            ],
            'server' => [
                'codec' => env('RPC_SERVER_CODEC', 'tars'),
                'paths' => ['/', '/rpc'],
                'middlewares' => [],
                'services' => [
                    'demo.DemoService' => [
                        'class' => \App\rpc\DemoServiceImpl::class,
                        'ns' => 'demo',
                        'version' => '1.0',
                    ],
                ],
            ],
        ],
    ],
];
```

## 5. 序列化与 DTO

客户端 DTO 序列化依赖 `SerializerInterface`；返回值反序列化依赖：

- 方法 PHP 原生返回类型
- PHPDoc 返回类型（`@return Order[]` 等）

因此建议接口方法声明明确返回类型，复杂数组使用 PHPDoc 标注元素类型。

## 6. 缓存与连接池

RPC 模块本身不配置缓存/连接池，但以下组件会用到：

- `ServiceDiscovery` 中间件使用 PSR-16 缓存
- `PooledTransporter` 使用 `kuiper\swoole\pool` 连接池
- 非 Swoole 环境需要 `kuiper\swoole\PoolConfiguration` 提供 `PoolFactoryInterface`

参考 [连接池](/modules/rpc/connection-pool) 和 [服务发现](/modules/rpc/service-discovery)。

## 7. 相关文档

- [客户端最佳实践](/modules/rpc/best-practices)：配置层次、超时、中间件顺序与排查清单
- [客户端](/modules/rpc/client)：接口定义与代理注入
