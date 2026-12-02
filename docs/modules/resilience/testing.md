# 弹性组件测试

## 测试概述

`kuiper/resilience` 的熔断器与重试器都是普通 PHP 对象（`CircuitBreakerImpl` /
`RetryImpl`），不依赖容器即可构造。时间与共享状态都可以替换：

- **时间**：注入 `MockClock` 手动推进，OPEN → HALF_OPEN 等待转换无需真实 sleep；
- **共享状态**：注入 `InMemoryStateStore`（final 类），每个测试实例私有；
- **统计**：注入 `SimpleCounterFactory`（进程内内存计数器）+
  `MetricsFactoryImpl`。

框架自身测试（`resilience/tests/`）全部基于这组替身，业务项目照搬即可。

## 测试替身清单

core 模块提供以下测试替身（位于 `resilience/src/core/`，随库发布）：

| 替身 | 用途 | 关键方法 |
|---|---|---|
| `kuiper\resilience\core\MockClock` | 手动推进的假时钟 | `tick($millis)` / `sleep($millis)` 推进内部时间，`getTimeInMillis()` / `getEpochSecond()` 读取 |
| `kuiper\resilience\circuitbreaker\InMemoryStateStore` | 进程内熔断状态存储（final 类） | `getState()` / `setState()` / `getOpenAt()` / `getAttempts()` / `clear()` |

另有 `kuiper\resilience\tests\support\TracedSimpleCounterFactory`（继承
`AbstractCounterFactory`）：记录每次计数器操作的调用轨迹（`getActions()`），
用于断言统计行为。**它位于框架的 `resilience/tests/support/` 目录，不随库
发布**；业务项目需要同类替身时可参照其源码自行实现。

## 用 MockClock 驱动熔断器状态转换

把同一个 `MockClock` 实例同时注入熔断器与 `InMemoryStateStore`，OPEN →
HALF_OPEN 的等待判断就完全由 `tick()` 控制（参考
`resilience/tests/circuitbreaker/CircuitBreakerImplTest.php`）：

```php
<?php

declare(strict_types=1);

namespace App\Tests\Resilience;

use kuiper\resilience\circuitbreaker\CircuitBreakerConfig;
use kuiper\resilience\circuitbreaker\CircuitBreakerImpl;
use kuiper\resilience\circuitbreaker\InMemoryStateStore;
use kuiper\resilience\circuitbreaker\State;
use kuiper\resilience\circuitbreaker\exception\CallNotPermittedException;
use kuiper\resilience\core\MetricsFactoryImpl;
use kuiper\resilience\core\MockClock;
use kuiper\resilience\core\SimpleCounterFactory;
use PHPUnit\Framework\TestCase;

class CircuitBreakerTest extends TestCase
{
    public function testOpenWaitIntervalIsClockDriven(): void
    {
        $clock = new MockClock();
        $counterFactory = new SimpleCounterFactory();
        $breaker = new CircuitBreakerImpl(
            'breaker.svc',
            CircuitBreakerConfig::builder()
                ->setSlidingWindowSize(4)
                ->setMinimumNumberOfCalls(4)
                ->setFailureRateThreshold(50)
                ->setPermittedNumberOfCallsInHalfOpenState(2)
                ->setWaitIntervalInOpenState(1000)
                ->setIgnoreExceptions([\InvalidArgumentException::class])
                ->build(),
            $clock,
            new InMemoryStateStore($clock),
            $counterFactory,
            new MetricsFactoryImpl($clock, $counterFactory)
        );

        // 4 次失败达到最小调用量与失败率阈值 -> OPEN
        for ($i = 0; $i < 4; ++$i) {
            try {
                $breaker->call(static fn () => throw new \RuntimeException('boom'));
                $this->fail('call should rethrow the exception');
            } catch (\RuntimeException) {
                // expected
            }
        }
        $this->assertSame(State::OPEN, $breaker->getState());

        // 未到等待时长：保持 OPEN 并拒绝调用
        $clock->tick(500);
        try {
            $breaker->call(static fn (): string => 'ok');
            $this->fail('open circuit should reject the call');
        } catch (CallNotPermittedException) {
            // expected
        }
        $this->assertSame(1, $breaker->getMetrics()->getNumberOfNotPermittedCalls());

        // MockClock 推进超过等待时长，下一次调用触发 OPEN -> HALF_OPEN
        $clock->tick(501);
        $breaker->call(static fn (): string => 'ok');
        $this->assertSame(State::HALF_OPEN, $breaker->getState());
    }
}
```

要点：

- `CircuitBreakerConfig::builder()` 的窗口、阈值、半开配额全部可调，测试用
  小窗口（4 次调用）让状态转换在几行代码内完成；
- `setIgnoreExceptions([...])` 里的异常原样抛出且**不计入失败**
  （`getMetrics()->getNumberOfFailedCalls()` 为 0），默认忽略
  `RpcResponseException` 与 `\InvalidArgumentException`；
- 递增退避（`setWaitIntervalFunctionInOpenState`）配合 `InMemoryStateStore`
  持久化的 `attempts` 验证，见同一测试文件的
  `testOpenWaitIntervalUsesPersistedAttempts`。

## 直接测试 InMemoryStateStore

`InMemoryStateStore` 是 final 类，可直接实例化做单元测试
（参考 `resilience/tests/circuitbreaker/InMemoryStateStoreTest.php`）：

```php
public function testStateStoreRoundTrip(): void
{
    $store = new InMemoryStateStore();

    $this->assertSame(State::CLOSED, $store->getState('demo'));

    $store->setState('demo', State::OPEN);
    $this->assertGreaterThan(0, $store->getOpenAt('demo'));   // OPEN 时记录时间戳

    $store->setAttempts('demo', 3);
    $this->assertSame(3, $store->getAttempts('demo'));        // 递增退避依赖的尝试次数

    $store->clear('demo');
    $this->assertSame(State::CLOSED, $store->getState('demo'));
    $this->assertSame(0, $store->getOpenAt('demo'));
}
```

## 测试重试器

`RetryImpl` 同样直接构造。测试退避时把 `setJitter(0)` 关掉，避免随机等待
干扰断言（参考 `resilience/tests/retry/RetryImplTest.php`）：

```php
use kuiper\resilience\retry\RetryConfig;
use kuiper\resilience\retry\RetryImpl;
use kuiper\resilience\retry\exception\MaxRetriesExceededException;

public function testRetriesUntilSuccess(): void
{
    $retry = new RetryImpl(
        'retry.test',
        RetryConfig::builder()
            ->setMaxAttempts(3)
            ->setJitter(0)
            ->build(),
        new MockClock(),
        new SimpleCounterFactory()
    );

    $calls = 0;
    $result = $retry->call(static function () use (&$calls): string {
        ++$calls;
        if ($calls < 3) {
            throw new \RuntimeException('transient');
        }

        return 'ok';
    });

    $this->assertSame('ok', $result);
    $this->assertSame(3, $calls);
    $this->assertSame(1, $retry->getMetrics()->getNumberOfSuccessfulCallsWithRetryAttempt());
}

public function testExhaustedRetriesWrapException(): void
{
    $retry = new RetryImpl(
        'retry.exhausted',
        RetryConfig::builder()
            ->setMaxAttempts(2)
            ->setFailAfterMaxAttempts(true)
            ->setJitter(0)
            ->build(),
        new MockClock(),
        new SimpleCounterFactory()
    );

    try {
        $retry->call(static fn (): string => throw new \RuntimeException('always fails'));
        $this->fail('should throw MaxRetriesExceededException');
    } catch (MaxRetriesExceededException $e) {
        $this->assertSame('always fails', $e->getPrevious()?->getMessage());
    }
}
```

重试计数保存在每次 `decorate()` 调用创建的 `RetryState` 上，同一 `RetryImpl`
实例的连续调用互不干扰——这是协程并发复用的前提，值得像
`testConsecutiveCallsHaveIndependentRetryState` 一样为它写显式用例。

## 测试 RPC 中间件

`middleware\Retry` / `middleware\CircuitBreaker` 按 RPC 方法名创建熔断器 /
重试器，测试时 mock 工厂断言创建键（参考 `resilience/tests/middleware/RetryTest.php`）：

```php
<?php

declare(strict_types=1);

namespace App\Tests\Resilience;

use kuiper\resilience\middleware\Retry as RetryMiddleware;
use kuiper\resilience\retry\Retry;
use kuiper\resilience\retry\RetryFactory;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\RpcRequestHandlerInterface;
use PHPUnit\Framework\TestCase;

class RetryMiddlewareTest extends TestCase
{
    public function testRetriesByServiceAndMethodName(): void
    {
        $request = new RpcRequest(new RpcMethod(
            'demo.DemoService',
            new ServiceLocatorImpl('DemoService', 'demo', '1.0'),
            'hello',
            []
        ));
        $response = $this->createMock(RpcResponseInterface::class);
        $handler = $this->createMock(RpcRequestHandlerInterface::class);

        $retry = $this->createMock(Retry::class);
        $factory = $this->createMock(RetryFactory::class);
        // 重试器按「服务名::方法名」区分
        $factory->expects($this->once())
            ->method('create')
            ->with('DemoService::hello')
            ->willReturn($retry);
        $retry->expects($this->once())
            ->method('call')
            ->with([$handler, 'handle'], $request)
            ->willReturn($response);

        $middleware = new RetryMiddleware($factory);
        $this->assertSame($response, $middleware->process($request, $handler));
    }
}
```

对照：熔断器中间件按**服务名**（不带方法名）创建
（`CircuitBreakerFactory::create('DemoService')`）。

## 测试最佳实践

- **Clock 一致**：`MockClock` 必须同时注入熔断器、`InMemoryStateStore` 与
  `MetricsFactoryImpl`，共用同一时间线，否则 OPEN 等待判断会出现两套时钟；
- **消除随机**：重试配置测试固定 `setJitter(0)`；协程版 `Clock` 的行为测试
  见 `resilience/tests/core/SwooleCoroutineClockTest.php`；
- **每个用例独立构造**：`CircuitBreakerImpl` / `RetryImpl` 实例状态与计数器
  按名称缓存在工厂里，测试间复用工厂会串数据；
- **协程等待**：业务替换协程版 `Clock` 后，用真实协程调度验证重试等待不阻塞
  其它协程（框架已覆盖 `SwooleCoroutineClockTest`）。

## 下一步

- [熔断器](/modules/resilience/circuitbreaker)：状态机与失败率判定语义
- [重试器](/modules/resilience/retry)：异常分类与退避算法
- [配置与装配](/modules/resilience/configuration)：Bean 装配与 StateStore 选型
