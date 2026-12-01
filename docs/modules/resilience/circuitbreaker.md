# 熔断器（Circuit Breaker）

## 状态机

五态状态机：

```mermaid
stateDiagram-v2
    CLOSED --> OPEN: 失败率/慢调用率超阈值
    OPEN --> HALF_OPEN: 等待时长结束
    HALF_OPEN --> CLOSED: 探测结果达标
    HALF_OPEN --> OPEN: 探测失败率超标或配额耗尽
```

| 状态 | 行为 |
|---|---|
| `CLOSED` | 正常放行所有请求，滑动窗口统计调用结果 |
| `OPEN` | 拒绝所有请求（抛 `CallNotPermittedException`），等待 `wait_interval_in_open_state` 毫秒 |
| `HALF_OPEN` | 只放行 `permitted_number_of_calls_in_half_open_state` 个探测请求，其余拒绝 |
| `FORCED_OPEN` | 运维强制熔断，始终拒绝 |
| `DISABLED` | 运维禁用，不拦截也不统计 |

状态通过 `StateStore` 持久化，每次调用前 `CircuitBreakerImpl::reset()` 会从
状态存储恢复——Swoole 多 worker 或多实例共享存储时，状态变更能被其他进程感知。

## 工作流程

`$circuitBreaker->call($fn, ...$args)` 的执行路径：

1. 从 `StateStore` 恢复当前状态
2. `acquirePermission()`：状态不允许时抛 `CallNotPermittedException`
3. 执行调用并计时
4. 按结果分类记录：
   - 返回值命中 `result_predicate` → 记为失败（包装成 `ResultWasFailureException`）
   - 异常命中 `ignore_exceptions` → 归还许可、不计入统计，原样抛出
   - 异常命中 `record_exceptions`（未配置时**所有异常默认记为失败**）→ 记入滑动窗口
   - 其余情况 → 记为成功
5. 记录后检查阈值，超标则转入 `OPEN` 并分发事件

> 注意：捕获 `\Throwable`（含 `\Error`）。`TypeError` 等编程错误同样计入
> 失败统计——绕过统计会让熔断器对编程错误视而不见；如需豁免，把它加入
> `ignore_exceptions`。

## 触发条件

CLOSED 状态下每次调用记录后计算两个比率：

- **失败率** = 失败次数 / 总次数
- **慢调用率** = 慢调用次数 / 总次数（耗时超过 `slow_call_duration_threshold` 毫秒记为慢调用）

任一比率达到阈值即转 `OPEN`。**样本数（窗口内调用次数）少于
`minimum_number_of_calls` 时不判定**——避免低流量时因一两次失败误熔断。

计数型窗口下实际门槛为 `min(minimum_number_of_calls, sliding_window_size)`；
半开状态窗口大小即 `permitted_number_of_calls_in_half_open_state`，因此半开
探测完成配额数量后即会做出转 CLOSED / OPEN 的判定（例如默认配置下半开 10 次
探测后判定）。

### 半开状态判定

- 探测结果达标（比率低于阈值）→ 转 `CLOSED`，重置主窗口统计
- 探测失败率 / 慢调用率超标 → 转 `OPEN`，重新计时
- 配额耗尽（探测请求占满）→ **保持半开**并拒绝新请求，转 `CLOSED` / `OPEN`
  完全由探测结果判定驱动，避免探测还在执行时被新请求提前打回 `OPEN`
- 样本未达半开门槛 → 保持半开，继续等剩余配额

## 配置

配置键 `application.resilience.circuitbreaker`，支持 `default` 段 +
按熔断器名称的覆盖段，键名支持下划线（`failure_rate_threshold`）与驼峰
（`failureRateThreshold`）两种写法：

```yaml
application:
  resilience:
    circuitbreaker:
      default:
        failure_rate_threshold: 50
        sliding_window_size: 100
        minimum_number_of_calls: 20
      demo.DemoService:            # 覆盖指定熔断器
        minimum_number_of_calls: 5
```

| 配置键 | 默认值 | 说明 |
|---|---|---|
| `failure_rate_threshold` | 50 | 失败率阈值（百分比） |
| `slow_call_rate_threshold` | 100 | 慢调用率阈值（100 = 默认不因慢调用熔断） |
| `slow_call_duration_threshold` | 10000 | 慢调用判定耗时（毫秒） |
| `sliding_window_type` | `count_based` | `count_based`（最近 N 次）/ `time_based`（最近 N 秒） |
| `sliding_window_size` | 100 | 窗口大小（次数或秒数） |
| `minimum_number_of_calls` | 100 | 判定前所需最少样本数 |
| `wait_interval_in_open_state` | 60000 | OPEN 状态等待时长（毫秒） |
| `permitted_number_of_calls_in_half_open_state` | 10 | 半开探测配额 |
| `max_wait_duration_in_half_open_state` | 0 | 半开最长停留（毫秒，0 = 不限，当前实现未使用） |
| `ignore_exceptions` | 装配默认见 [总览](/modules/resilience/index#默认异常策略) | 忽略的异常类名列表（不计入成功也不计入失败） |
| `record_exceptions` | `[]`（空 = 所有异常记为失败） | 记为失败的异常类名列表 |

> 配置文件只能设置以上标量 / 列表项。`result_predicate`、
> `ignore_exception_predicate`、`record_exception_predicate` 与自定义等待时间
> 函数只能通过 `CircuitBreakerConfigBuilder` 编程式设置（`newInstance()` 或自行
> 构造 `CircuitBreakerImpl`）。

编程式配置：

```php
use kuiper\resilience\circuitbreaker\CircuitBreakerConfig;

$config = CircuitBreakerConfig::builder()
    ->setFailureRateThreshold(30)
    ->setMinimumNumberOfCalls(10)
    ->setWaitIntervalInOpenState(30000)          // 固定等待
    ->setWaitIntervalFunctionInOpenState(         // 或按进入次数动态计算
        fn (int $attempts): int => min(30000 * $attempts, 300000))
    ->setResultPredicate(fn (mixed $result): bool => $result['code'] === 'ERROR')
    ->build();
```

## 指标

`$circuitBreaker->getMetrics()` 返回 `CircuitBreakerMetrics`：

| 方法 | 说明 |
|---|---|
| `getFailureRate()` | 失败率（百分比），样本不足返回 `-1.0` |
| `getSlowCallRate()` | 慢调用率（百分比），样本不足返回 `-1.0` |
| `getNumberOfBufferedCalls()` | 窗口内总调用次数 |
| `getNumberOfSuccessfulCalls()` / `getNumberOfFailedCalls()` | 成功 / 失败次数 |
| `getNumberOfSlowCalls()` / `getNumberOfSlowSuccessfulCalls()` / `getNumberOfSlowFailedCalls()` | 慢调用细分 |
| `getNumberOfNotPermittedCalls()` | 被熔断拒绝的次数 |
| `reset()` | 清零（转入 CLOSED 时自动调用） |

## 事件

通过 `EventDispatcherInterface` 分发，可实现
`kuiper\event\EventListenerInterface` 或标注 `#[EventListener]` 订阅：

| 事件 | 时机 |
|---|---|
| `CircuitBreakerOnSuccess` | 调用成功（含被忽略异常之外的正常返回） |
| `CircuitBreakerOnError` | 调用失败（计入失败统计） |
| `CircuitBreakerOnIgnoredError` | 异常命中忽略规则 |
| `CircuitBreakerOnFailureRateExceeded` | 失败率超阈值（转 OPEN 前） |
| `CircuitBreakerOnSlowCallRateExceeded` | 慢调用率超阈值（转 OPEN 前） |
| `CircuitBreakerOnStateTransition` | 状态转换（含 from / to） |

## 异常类型

| 异常 | 说明 |
|---|---|
| `exception\CallNotPermittedException` | OPEN / HALF_OPEN 配额耗尽时调用被拒 |
| `exception\IllegalStateTransitionException` | 非法状态转换（见下方已知限制） |
| `exception\ResultWasFailureException` | 返回值命中 result predicate 时包装的异常 |

三者均实现 `kuiper\resilience\core\ResilienceException` 标记接口。

## 运维操作

`CircuitBreakerImpl` 提供 `transitionToForcedOpenState()`（强制熔断）与
`transitionToDisabledState()`（禁用）。转换表允许**任意状态**进入这两个运维
状态，也允许从它们回到 `CLOSED` / `OPEN` / `HALF_OPEN`：

```php
$impl = $factory->newInstance('demo.DemoService'); // 或对 create() 结果断言类型
$impl->transitionToForcedOpenState();
$impl->transitionToCloseState();                    // 恢复
```

自然转换仍受状态机约束（`CLOSED`→`OPEN`→`HALF_OPEN`→`CLOSED`/`OPEN`），
越界转换抛 `IllegalStateTransitionException`。

## 已知行为与限制

1. **`\Error` 同样统计**：捕获 `\Throwable`，`TypeError` 等编程错误计入失败
   统计（重试器默认不重试 `\Error`，如需豁免加入 `ignore_exceptions`）。
2. **多进程下指标是近似值**：滑动窗口的分片轮转指针（headIndex）是进程内的，
   分片与总量计数器是共享的；多 worker 并发写时「最近 N 次」窗口的减法更新会
   失真，跨进程部署请以失败率趋势参考，勿当精确值。
3. **attempts 随状态持久化**：转入 OPEN 等状态时 attempts 会写入 StateStore，
   `reset()` 从存储恢复状态时一并恢复累计次数（未存储时按第 1 次计算），
   自定义等待时间函数在跨进程 / 多次熔断场景下能拿到累计次数；内存实现的
   StateStore 进程重启后 attempts 归零，等待时长退回首次值。
