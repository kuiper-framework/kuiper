# 弹性组件（Resilience）

熔断器与重试器，用于保护服务调用不受下游故障的级联影响。从 v0.8 的
`kuiper/resilience` 独立模块重新并入框架，命名空间与类名保持
`kuiper\resilience\*` 不变。

模块由 `kuiper\resilience\ResilienceConfiguration` 自动装配（通过
composer.json 的 `extra.kuiper.configuration` 注册，无需手动配置），
配置键为 `application.resilience.circuitbreaker` 与 `application.resilience.retry`。

## 特性

- ✅ **熔断器**：五态状态机（CLOSED / OPEN / HALF_OPEN / FORCED_OPEN / DISABLED），
  失败率 + 滑动窗口判定，最少调用数门槛，慢调用检测
- ✅ **重试器**：可配置异常分类、指数退避（2^n，上限 10s）+ 随机抖动、
  `failAfterMaxAttempts`、四象限指标
- ✅ **可插拔时钟**：等待与计时全部走 `Clock` 接口，Swoole 协程环境可替换为协程 sleep
- ✅ **可插拔计数器**：内存 / Swoole Table / Swoole Atomic / Redis 四种实现，
  支撑进程内与跨进程共享
- ✅ **状态共享**：熔断状态支持内存 / Swoole Table（同进程多 worker）/ Redis（跨机器）
- ✅ **事件分发**：熔断器 6 类事件、重试器 4 类事件，接入 OTel 指标或告警
- ✅ **RPC 中间件**：`kuiper\resilience\middleware\{CircuitBreaker,Retry}` 开箱即用

## 模块结构

```text
src/resilience/
├── ResilienceConfiguration.php   # 容器装配（自动注册，6 个 Bean）
├── middleware/                    # RPC 客户端中间件（见「中间件」页）
│   ├── CircuitBreaker.php
│   └── Retry.php
├── core/                          # 时钟 / 计数器 / 滑动窗口指标（见「核心组件」页）
├── circuitbreaker/                # 熔断器（见「熔断器」页）
└── retry/                         # 重试器（见「重试器」页）
```

## 快速开始

### 熔断器

```php
use kuiper\resilience\circuitbreaker\CircuitBreakerFactory;

$circuitBreaker = $container->get(CircuitBreakerFactory::class)->create('demo.DemoService');

$result = $circuitBreaker->call(function () {
    return callRemoteService();
});
```

熔断打开时抛出
`kuiper\resilience\circuitbreaker\exception\CallNotPermittedException`，
调用方可捕获它做降级。

### 重试器

```php
use kuiper\resilience\retry\RetryFactory;

$retry = $container->get(RetryFactory::class)->create('demo.DemoService::getUser');

$result = $retry->call(function () {
    return callRemoteService();
});
```

### 作为 RPC 中间件

```php
// application.rpc 的客户端中间件配置
'middlewares' => [
    \kuiper\resilience\middleware\CircuitBreaker::class,
    \kuiper\resilience\middleware\Retry::class,
],
```

## 默认异常策略

装配时默认注入 `ignore_exceptions`：

- `kuiper\rpc\exception\RpcResponseException` —— RPC 业务错误
- `\InvalidArgumentException` —— 参数错误

这类异常**既不计入熔断失败、也不触发重试**——请求本身有问题（参数不对、
业务校验失败），重试与熔断都没有意义。业务可通过配置覆盖（见各专题页）。

## 文档导航

| 文档 | 内容 |
|---|---|
| [熔断器](/modules/resilience/circuitbreaker) | 状态机、失败率判定、配置项、指标、事件、已知行为 |
| [重试器](/modules/resilience/retry) | 异常分类语义、退避算法、配置项、指标、事件 |
| [中间件](/modules/resilience/middleware) | RPC 客户端中间件用法、与轻量版对照 |
| [配置与装配](/modules/resilience/configuration) | Bean 装配、StateStore 选型、多进程 / 协程注意事项 |
