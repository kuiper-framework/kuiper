# RPC 中间件

`kuiper\resilience\middleware\` 下提供两个 RPC 客户端中间件，把熔断器与重试器
接入 RPC 调用链，无需手写 `call()` 包装。

## 用法

在 RPC 客户端中间件配置里写类名即可（`application.rpc.default.middlewares` 或
各服务配置的 `middlewares` 键，见 [RPC 模块 · 中间件](/modules/rpc/middleware)）：

```yaml
application:
  rpc:
    default:
      middlewares:
        - kuiper\resilience\middleware\CircuitBreaker
        - kuiper\resilience\middleware\Retry
```

两个中间件都只依赖工厂接口，容器自动注入 `CircuitBreakerFactory` /
`RetryFactory`（由 [ResilienceConfiguration](/modules/resilience/configuration) 装配）。

## 实例命名

| 中间件 | 实例名称 | 对应配置段 |
|---|---|---|
| `middleware\CircuitBreaker` | 服务定位器名称（如 `demo.DemoService`） | `application.resilience.circuitbreaker.{服务名}` |
| `middleware\Retry` | `服务名::方法名`（如 `demo.DemoService::getUser`） | `application.resilience.retry.default` / `{服务名}` / `{服务名::方法名}` |

因此可以为不同服务 / 不同方法配置不同的熔断与重试策略。

熔断拒绝抛
`kuiper\resilience\circuitbreaker\exception\CallNotPermittedException`（轻量版
抛 `RuntimeException`），调用方可据此降级。

## 与轻量版对照

`kuiper\rpc\client\middleware\{CircuitBreaker,Retry}` 是 RPC 模块内置的轻量版，
两个实现独立并存，按需选择：

| 能力 | 轻量版<br>`rpc\client\middleware` | resilience 版<br>`resilience\middleware` |
|---|---|---|
| 熔断判定 | 固定失败计数（默认 5 次即熔断） | 失败率 + 滑动窗口 + 最少调用数门槛 + 慢调用率 |
| 异常分类 | 全部异常计入失败 | `ignore_exceptions` / `record_exceptions` 可配置 |
| 半开探测 | 单个探测请求 | 可配置配额（默认 10），完成配额后按结果判定 |
| 状态共享 | 进程内属性 | `StateStore`：内存 / Swoole Table / Redis |
| 事件 | 熔断器可选指标接口 | 6 类熔断事件 + `EventDispatcher` |
| 重试异常范围 | 仅 `ConnectionException` / `RequestException` | 可配置（默认忽略业务异常与参数错误） |
| 退避 | 线性（`waitMs × attempt`），`usleep` 阻塞 | 指数退避（上限 10s）+ 抖动，`Clock` 可替换为协程 sleep |
| 幂等控制 | 方法名通配符模式 | 无（重试语义由异常分类承担，写操作建议配合熔断 ignore 配置） |

**推荐使用 resilience 版**。轻量版适合快速兜底；需要精细控制失败判定、状态
共享或事件告警时用 resilience 版。

## 执行顺序建议

熔断器在外层（`middlewares` 数组中熔断器在前）时，一次 RPC 在熔断器看来只算
**一次调用**——它看到的是重试链的最终结果；熔断器在内层时，每次重试都会被
熔断器单独计入，调用量被重试次数放大。按下游故障保护的本意，推荐熔断器在外层：

```yaml
middlewares:
  - kuiper\resilience\middleware\CircuitBreaker   # 先经过（外层）
  - kuiper\resilience\middleware\Retry            # 后经过（内层）
```

> 注意：重试会放大调用量。熔断器把每次重试的失败都计入窗口，重试次数多时
> 失败率会快速达到阈值——这通常是期望行为（下游已不可用时尽快熔断），
> 但配置 `max_attempts` 时应与 `minimum_number_of_calls`、窗口大小一起权衡。
>
> 同时要配置 RPC 客户端的 `timeout` / `connect_timeout`：客户端默认不设超时，
> 下游无响应时单次调用会一直挂住，重试会把挂起时间成倍放大，熔断器也就迟迟
> 等不到失败样本。详见 [RPC 客户端最佳实践](/modules/rpc/best-practices#3-超时必须显式配置)。
