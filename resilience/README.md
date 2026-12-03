# Kuiper Resilience

熔断器与重试器，保护服务调用不受下游故障的级联影响：熔断器按失败率 + 滑动窗口判定开路，重试器支持异常分类与指数退避；可插拔时钟/计数器/状态存储（内存、Swoole Table、Redis），并提供 RPC 客户端中间件。

## 安装

```bash
composer require kuiper/resilience
```

## 使用示例

```php
use kuiper\resilience\circuitbreaker\CircuitBreakerFactory;
use kuiper\resilience\retry\RetryFactory;

$circuitBreaker = $container->get(CircuitBreakerFactory::class)->create('demo.DemoService');
$result = $circuitBreaker->call(fn () => callRemoteService());

$retry = $container->get(RetryFactory::class)->create('demo.DemoService::getUser');
$result = $retry->call(fn () => callRemoteService());
```

熔断打开时抛 `CallNotPermittedException`，调用方可捕获它做降级。RPC 客户端可在 `application.rpc` 的 `middlewares` 配置里直接启用 `CircuitBreaker` / `Retry` 中间件。

## 文档

[弹性组件](https://kuiper-framework.github.io/modules/resilience/)
