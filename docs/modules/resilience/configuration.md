# 配置与装配

## 自动装配

`kuiper\resilience\ResilienceConfiguration` 通过 composer.json 的
`extra.kuiper.configuration` 自动注册，业务无需任何配置即可使用。它注册 6 个
Bean：

| Bean | 默认实现 | 说明 |
|---|---|---|
| `core\CounterFactory` | `SimpleCounterFactory` | 进程内内存计数器 |
| `circuitbreaker\StateStore` | 按环境选择（见下文） | 熔断状态存储 |
| `core\Clock` | `SimpleClock` | 系统时钟，等待用 `usleep` |
| `core\MetricsFactory` | `MetricsFactoryImpl` | 滑动窗口指标，按名称缓存 |
| `circuitbreaker\CircuitBreakerFactory` | `CircuitBreakerFactoryImpl` | 读 `application.resilience.circuitbreaker` |
| `retry\RetryFactory` | `RetryFactoryImpl` | 读 `application.resilience.retry` |

装配时还会把默认的 `ignore_exceptions`（`RpcResponseException`、
`\InvalidArgumentException`）合并进 `application.resilience.{circuitbreaker,retry}.default`
——`mergeWhenAbsent` 语义，业务已配置时不覆盖。

配置读取通过 `ConfigInterface` 完成；两个工厂构造器接受的 `ConfigInterface`
参数为空（CLI 自定义容器等场景）时，熔断器工厂退回内置默认配置。

## StateStore 选型

`StateStore` 默认按环境选择：

| 环境 | 实现 | 共享范围 |
|---|---|---|
| 有 ext-swoole | `SwooleTableStateStore` | 同一 Server 进程的多个 worker |
| 无 ext-swoole | `InMemoryStateStore` | 仅当前进程 |

需要**跨机器**共享熔断状态时，自行注册 `RedisStateStore`：

```php
// src/container.php
use kuiper\resilience\circuitbreaker\RedisStateStore;
use kuiper\resilience\circuitbreaker\StateStore;

$redis = new \Redis();
$redis->connect('redis-host', 6379);

return [
    // ...
    StateStore::class => \DI\factory(fn (): StateStore => new RedisStateStore($redis)),
];
```

Redis 存储使用三个键：`{keyPrefix}{name}`（状态值）、`{keyPrefix}open{name}`
（进入 OPEN 的时间戳）与 `{keyPrefix}attempts{name}`（累计尝试次数，用于
递增退避），`keyPrefix` 默认 `circuitbreaker`。

三个 StateStore 实现都接受可选的 `Clock` 构造参数（默认 `SimpleClock`），
进入 OPEN 的时间戳经它记录——与熔断器共用同一 `Clock` 实例即可保证 OPEN
等待判断的时间线一致；容器装配时 autowire 自动注入 `Clock` Bean。

### Swoole 部署注意

`Swoole\Table` 与 `Swoole\Atomic` 必须在 **worker 进程 fork 之前**创建才能跨
worker 共享；在 worker 内创建则是各进程私有。框架默认的 `StateStore` Bean 是
惰性创建的——若首次使用发生在请求处理中（各 worker 各自创建），「跨 worker
共享」会失效。

Swoole Server 场景请在启动阶段预热一次：

```php
// Server start 之前（如启动脚本 / beforeStart 阶段）
$container->get(\kuiper\resilience\circuitbreaker\StateStore::class);
```

同理，若替换为 `SwooleTableCounterFactory` / `SwooleAtomicCounterFactory`，也需
在 fork 前实例化对应 Bean。

## 计数器与指标工厂

`CounterFactory` 决定统计数据的共享范围，替换方式同上：定义一个**返回该接口的
配置类 Bean**（`CounterFactory::class`）。注意：替换必须写在**配置类**里——
配置类的定义优先级高于 `addDefinitions()`，用 `addDefinitions()` 覆盖不会生效；
用户自己的配置类又晚于框架自动装配，因此可以覆盖框架默认实现：

| 实现 | 共享范围 | 备注 |
|---|---|---|
| `SimpleCounterFactory` | 进程内 | 默认；PHP-FPM / CLI 场景 |
| `SwooleTableCounterFactory` | 同 Server 多 worker | 构造参数为 Table 行数（默认 1024），需 fork 前创建 |
| `SwooleAtomicCounterFactory` | 同 Server 多 worker | 每个计数器一个 `Swoole\Atomic`，需 fork 前创建 |
| `RedisCounterFactory` | 跨机器 | 每次统计多次 Redis 往返，**仅建议配合大窗口低频使用**，默认滑动窗口每次记录涉及几十次计数器操作，延迟敏感场景慎用 |

`MetricsFactory` 按名称缓存指标实例；同名但窗口类型 / 大小变化时重建。滑动
窗口每个分片 5 个计数器 + 总量 5 个计数器，因此计数器数量 ≈ 熔断器数量 ×
(窗口大小 + 1) × 5，`SwooleTableCounterFactory` 配置 Table 行数时注意容量。

## 多进程与协程注意事项

- **状态与指标是两层**：熔断状态（StateStore）跨进程共享后，OPEN 会被所有
  worker 感知；但滑动窗口指标的分片轮转在各进程独立进行（共享计数器上做
  近似聚合），多进程下失败率是近似值，见
  [熔断器 · 已知行为](/modules/resilience/circuitbreaker#已知行为与限制)。
- **重试器实例状态**：重试计数保存在每次 `decorate()` 调用创建的 `RetryState` 上，
  `RetryImpl` 实例可被协程并发复用而互不干扰（有测试
  `testConsecutiveCallsHaveIndependentRetryState` 覆盖），见
  [重试器 · 已知行为](/modules/resilience/retry#已知行为与限制)。
- **Clock 替换**：默认 `SimpleClock::sleep()` 用 `usleep`，协程环境下会阻塞整个
  worker。协程场景注入协程版 `Clock`（`sleep` 实现为 `\Swoole\Coroutine::sleep`
  或通道超时）即可让重试等待不阻塞其它协程。

## 测试支持

core 模块提供两类测试替身：

- `MockClock`：手动推进的假时钟（`tick()` / `sleep()` 推进内部时间）。把它同时
  注入熔断器与 `InMemoryStateStore`，OPEN → HALF_OPEN 的等待转换即可在测试中
  用 `tick()` 驱动（无需真实 sleep），参考
  `tests/resilience/circuitbreaker/CircuitBreakerImplTest.php`。
- `TracedSimpleCounterFactory`：记录每次计数器操作的调用轨迹（`getActions()`），
  用于断言统计行为。

`InMemoryStateStore` 为 final 类，可直接实例化做单元测试
（见 `tests/resilience/circuitbreaker/InMemoryStateStoreTest.php`）。
