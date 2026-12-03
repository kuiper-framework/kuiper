# RPC 客户端最佳实践

本页面向"把 RPC 客户端接入生产服务"的场景，聚焦配置方式、超时、中间件与
部署注意事项。各项配置的完整清单见[配置参考](/modules/rpc/configuration)，
客户端的接口定义与代理注入见[客户端](/modules/rpc/client)。

## 1. 配置层次与优先级

一个 RPC 客户端的配置由四层合并而成，**后者覆盖前者**：

| 优先级 | 来源 | 用途 |
|---|---|---|
| 1（最低） | `application.rpc.default` | 所有服务共享的默认值 |
| 2 | `application.rpc.services[]` | 按 `ns` + `service`（`version` 精确匹配优先）覆盖 |
| 3 | `#[RpcClient(endpoint: ...)]` | 接口 attribute 上写死的地址（v0.8 兼容写法） |
| 4（最高） | 环境变量 `RPC_{NS}_{SERVICE}__{KEY}` | 部署环境注入（k8s / 容器） |

`{NS}`、`{SERVICE}` 大写并把 `.` `\` `-` 换成 `_`（tars-generator 生成的
`winwin-event-bus` 这类带连字符的服务名才能做成合法的环境变量名）。

四层都没有提供 `host` 时，客户端以**自己的服务命名空间（ns）作为主机名**发起
调用（零配置寻址，与 v0.8 一致），端口默认 `8000`——见
[零配置寻址](/modules/rpc/configuration#零配置寻址-ns-作为主机名)。

常用键：

| 键 | 说明 |
|---|---|
| `host` / `port` / `path` | 服务地址（`path` 默认 `/rpc`） |
| `tls` | 是否 HTTPS（`port=443` 时自动启用） |
| `serialization` | 报文格式：`tars`（默认）或 `jsonrpc` |
| `timeout` / `connect_timeout` | 超时（秒），见下节 |
| `middlewares` | 客户端中间件列表，见第 4 节 |
| `service_discovery` | 服务发现开关与地址表 |

## 2. 可直接使用的配置模板

```yaml
application:
  rpc:
    default:
      serialization: tars
      path: /rpc
      # 超时必配（秒）
      connect_timeout: 2.0
      timeout: 10.0
      # 客户端中间件：数组第一个在最外层
      middlewares:
        - kuiper\rpc\client\middleware\AccessLog
        - kuiper\resilience\middleware\CircuitBreaker
        - kuiper\resilience\middleware\Retry
    services:
      - ns: winwin-ip
        service: IpObj
        host: winwin-ip
        port: 8000
        timeout: 5.0          # 这个服务更快，可以单独收紧
```

## 3. 超时：必须显式配置

### 为什么必须配

RPC 客户端默认**不设超时**（沿用 Guzzle 默认的"不超时"）。下游无响应时，
调用方会被一直挂住；如果还挂了重试中间件，挂起时间会被成倍放大：

```text
最坏耗时 ≈ max_attempts × timeout
```

真实案例（minikube 演练实测）：k8s Service 没有 endpoint 时 kube-proxy 是
DROP 而不是 REJECT，客户端 TCP 连接挂起，30 秒仍未返回；带 3 次重试的调用
要等上数分钟才失败——熔断器甚至来不及触发。

### 怎么配

| 配置 | 含义 | 建议值 |
|---|---|---|
| `connect_timeout` | 建立连接（含 DNS、TCP、TLS 握手）的超时 | 1–3 秒 |
| `timeout` | 单次请求的总超时（读+写） | 5–30 秒，按接口耗时定 |

> 实测提醒：`connect_timeout` 对**连接被拒**、握手慢的场景有效，但对**不可路由地址**
> （SYN 无响应，内核持续重传）可能不生效——此时兜底的是 `timeout`。所以
> `timeout` 才是必须配的那一项，`connect_timeout` 属于锦上添花。

三种写法，优先级从低到高：

```yaml
# 1) default 段（所有服务）
application:
  rpc:
    default:
      timeout: 10.0
      connect_timeout: 2.0

# 2) services 段（单个服务）
application:
  rpc:
    services:
      - ns: winwin-ip
        service: IpObj
        timeout: 5.0

# 3) 环境变量（部署时注入，优先级最高）
#    RPC_WINWIN_IP_IPOBJ__TIMEOUT=10
#    RPC_WINWIN_IP_IPOBJ__CONNECT_TIMEOUT=2
```

### 超时与其他组件的关系

- 超时抛出的是 `kuiper\rpc\exception\ConnectionException`，属于**可重试**异常：
  resilience 重试器默认会重试，熔断器默认记为失败并计入失败率——这正是
  "下游不响应"应有的行为。
- 业务错误（`RpcResponseException`）**不受超时影响**，也不该被重试（见
  [弹性组件 · 重试器](/modules/resilience/retry#异常分类)）。
- 重试次数与超时要一起算：`timeout=10` + `max_attempts=3` 的最坏耗时是 30 秒，
  超过上游网关的容忍时间就会被网关先切断，此时应减少 `max_attempts` 而不是
  调大 `timeout`。

## 4. 中间件：选型与顺序

### 配置方式

`middlewares` 接受**类名**（由容器解析，支持构造注入）或**中间件实例**：

```yaml
application:
  rpc:
    default:
      middlewares:
        - kuiper\rpc\client\middleware\AccessLog
        - kuiper\resilience\middleware\CircuitBreaker
        - kuiper\resilience\middleware\Retry
```

### 顺序语义

`middlewares` 数组的**第一个是最外层**（最先拿到请求、最后拿到响应）。
开启服务发现时，`ServiceDiscovery` 中间件会自动放到链首——它必须早于
codec 编码执行，才能替换请求地址。

推荐的客户端链路顺序：

```text
ServiceDiscovery（自动置顶）
  └─ AccessLog            记录调用耗时与结果
       └─ CircuitBreaker  熔断：失败率/慢调用率超阈值就短路
            └─ Retry      重试：指数退避 + 抖动
                 └─ Transporter / Codec   真正发出请求
```

- **熔断在外、重试在内**：熔断器统计的是"每次重试的原始结果"，失败率更快
  达到阈值，下游已不可用时能尽早短路。
- **重试在外、熔断在内**：熔断器只看到重试后的最终结果，失败率上升更慢，
  但对下游的压力更小。按业务选择，并在压测中验证。

### 中间件选型

| 中间件 | 用途 |
|---|---|
| `kuiper\rpc\client\middleware\AccessLog` | 调用日志（耗时、结果） |
| `kuiper\rpc\client\middleware\NormalizeArguments` | 参数归一化 |
| `kuiper\rpc\client\middleware\NamespaceAsHost` | 零配置寻址兜底：endpoint 的 host 为空时以服务命名空间补齐 |
| `kuiper\resilience\middleware\CircuitBreaker` | 完整熔断（失败率 + 滑动窗口 + 慢调用率），支持状态共享 |
| `kuiper\resilience\middleware\Retry` | 可配置异常分类、指数退避 + 抖动、指标与事件 |
| `kuiper\rpc\client\middleware\CircuitBreaker` / `Retry` | 轻量版（固定失败计数 / 固定异常类型），适合快速兜底 |

resilience 版中间件的完整配置见[弹性组件](/modules/resilience/index)。

## 5. 报文格式

`serialization` 决定请求与响应的编码方式：

- `tars`（默认）：TARS 报文，需要与 v0.8 服务端互通时用它。
- `jsonrpc`：严格 JSON-RPC 2.0，与标准 JSON-RPC 客户端互通时用它。

优先级：接口上 `#[RpcClient(serialization: ...)]`（**仅当值为 `tars` 时**生效）>
环境变量 `RPC_{NS}_{SERVICE}__SERIALIZATION`（经 envOptions 最后合并，会覆盖配置）>
配置里的 `serialization`；都没有时默认 `tars`。**两端格式必须一致**，否则表现为
"请求发出去了但响应解析失败"。

## 6. 容器化部署

- **用 Service 名做 host**：`host: winwin-ip`（集群内 DNS），不要写 Pod IP；
  更省事的是干脆不配 host——框架会用客户端的 `ns` 当主机名（ns 与 headless
  Service 同名时天然可用）。
- **路径与端口**：v0.9 的服务端在同一个端口上同时提供网页与 `/rpc`，
  `path` 默认就是 `/rpc`。
- **环境变量要真的进到进程**：PHP 的 `variables_order` 不含 `E` 时 `$_ENV` 为空，
  kuiper 的 `env()` 会回落到 `getenv()`，但用 `$_ENV` 直接读的地方仍拿不到；
  容器里建议用 `env` 注入或写 `.env` 文件。
- **前缀要对**：`#[RpcClient(ns: 'winwin-ip', service: 'IpObj')]` 对应的环境变量
  前缀是 `RPC_WINWIN_IP_IPOBJ__`。

## 7. 排查清单

配置"没生效"时按顺序检查：

1. **键名写错**：配置键是下划线（`connect_timeout`），环境变量是全大写
   （`__CONNECT_TIMEOUT`）。
2. **服务没匹配上**：`services[]` 段的 `ns` / `service` 必须与接口 attribute
   完全一致；`version` 精确匹配优先，留空表示通配。
3. **env 前缀算错**：服务名里的 `.` `-` 都要换成 `_`。
4. **中间件类没被解析**：类名会走容器 `get()`，构造依赖无法满足时会直接抛异常；
   自定义中间件请确保能被容器自动装配。
5. **状态不对**：熔断状态在内存里，命令行每次新进程不保持，验证要在常驻
   worker（Swoole / FrankenPHP）里做。

## 相关文档

- [客户端](/modules/rpc/client)：接口定义、代理注入、DTO 序列化
- [中间件](/modules/rpc/middleware)：中间件接口与自定义中间件
- [配置参考](/modules/rpc/configuration)：完整配置项与环境变量清单
- [弹性组件](/modules/resilience/index)：熔断与重试的参数与指标
- [服务发现](/modules/rpc/service-discovery)：地址表与负载均衡
