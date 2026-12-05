# kuiper/task 收尾质量轮总结报告（2026-12-05）

工作区：`wenbinye/task-final`（自 `wenbinye/task-integration` 切出）
基线定稿：merge `wenbinye/task-align`（1 commit 152aff4a，fast-forward）后开始
详细审校：[task-doc-audit-2.md](task-doc-audit-2.md)（对照表 / 测试盘点 / 未修观察项）

## 基线定稿与红线

- 冻结七接口（QueueInterface / PutOptions / TaskHandle / TaskCapabilities /
  ConsumerInterface / QueueStatInterface / exception/RetryException）对
  `wenbinye/task-integration` 的 diff：**七文件全部为 0 行**（开工时与收尾时各验一次，均通过）。
- 基线全量 phpunit（152aff4a）：**4455 tests / 12716 assertions，OK**；
  issues：Warnings 8 / Deprecations 1 / PHPUnit Deprecations 94 / Skipped 124，
  与任务书给定值完全一致。

## findings 清单（先验证后修，每条一 commit）

| # | 级别 | finding | 处置 | commit |
|---|---|---|---|---|
| audit-01 | 跨驱动一致性 | db/redis 驱动四处置点（成功 / RetryException 重投 / 超限 bury / 普通 bury）不派发 TaskProcessedEvent / TaskFailedEvent，仅 file/beanstalkd 有——Phase0 新增驱动漏接线，换驱动语义漂移 | 修复：processReserved 各处置点落地后派发；事件类 docblock 翻四驱动；docs 同步；DbQueueTest/RedisQueueTest 补四处置点断言 | `bd8b5be8` |
| audit-02 | 跨驱动一致性 | db/redis 驱动无 telemetry：构造不接 TaskTelemetry、无 PRODUCER/CONSUMER span、traceparent 不注入不提取——跨进程 trace 断链，docs「四驱动自动生效」承诺不成立 | 修复：构造加 `?TaskTelemetry`（null 零开销）；put/processReserved 埋点（ok/retried/buried outcome 与 file/beanstalkd 对齐）；两配置类接线；TaskTracePropagationTest 补 db/redis 用例 | `d12aaa57` |
| audit-03 | nit | TaskConsumerPool::onWorkerExit 主动停/停止路径不清理 workerForkTimes（stop 路径还漏 crashCounts）——workerId 不复用，纯进程内记账残留 | 修复：两条移除路径补对称 unset | `97c83645` |
| 文档-01 | docs | align 后 `docs/modules/task/index.md` 重试映射表与上限语义段仍写 `>=` 旧口径（「待后续版本统一」）；migration-v0.9.md 同类；能力矩阵脚注错字「✗→✓」 | 修复：映射表翻 `>`、重写为四驱动 N+2 统一表述 | `e49a7ff5` |

未修观察项（含判断依据）见 task-doc-audit-2.md §五：重试日志末次超界值（四驱动一致，无漂移）、fork 信号微窗口（drain 升级兜底）、配置键惯例差异（文档如实记载）、beanstalkd 无 kick API（冻结面外，原生工具覆盖）、非 task 包 3 个基线 phpstan 报错（cache/http-client，stash 对照确认非本轮引入）。

## 已知风险点复核结论（全部无需改码）

1. `BeanstalkQueue.php:383` FailRetry `releases <= maxRetries`：与声明重试路径
   （`:352` `>` 判定）同为 N+2 总运行数；`backoffDelay(releases)` 传 0 基计数，
   与 docblock「首次失败 base × 2⁰」一致。
2. RedisQueue 九个 Lua 脚本：租约竞态的 at-least-once 丢弃路径正确（ZREM 不匹配
   → retry/ack 幂等放弃）；毒 member 防御路径（FALLBACK_TTR 登记、不崩不丢）正确；
   member 8 段前缀解析（`%d+` 限界 + 贪心 `(.*)` 尾段）无歧义。
3. 编排池 fork：master/worker 信号处理分工正确（worker 私有 handler、master
   drain 循环超时 SIGTERM 重发 + 一次 SIGKILL）；端点自愈 / 短命崩溃退避 /
   健康检查宽限期逻辑与文档一致。
4. FileQueue 多实例回收：代码 docblock（`FileQueue.php:43-46`）与文档均明确
   「单实例消费语义精确，多实例可能重复投递，建议单实例部署」——代码与文档一致。

## 全量验证对照数据

| 项 | 基线（152aff4a） | 收尾（本轮 HEAD） | 结论 |
|---|---|---|---|
| tests | 4455 | **4474**（+19：audit-01/02 各 2 + 跨驱动参数化 15） | 只增 ✓ |
| assertions | 12716 | 12827 | 只增 ✓ |
| 状态 | OK | OK | ✓ |
| Warnings | 8 | 8 | 零变化 ✓ |
| Deprecations | 1 | 1 | 零变化 ✓ |
| PHPUnit Deprecations | 94 | 94 | 零变化 ✓（新增测试用 `#[DataProvider]` attribute 规避 docblock 弃用） |
| Skipped | 124 | 124 | 零变化 ✓（三真实服务均可用，新用例全跑非 skip） |
| phpstan（task/src） | 0 errors | 0 errors | 零新增 ✓ |
| php-cs-fixer（全量 783 文件） | — | 0 fixable | ✓ |
| VitePress build | — | 通过；`能力声明-capabilities` / `task-internals` 锚点 id 验证在产物 | ✓ |
| 真实服务 | beanstalkd 11300 / MySQL 23306 / redis 6379 | 全部可用，相关测试真实跑通 | ✓ |

## 遗留

1. `composer lint` 全量在 cache/src、http-client/src 有 3 个报错——本 worktree
   composer 依赖版本差异触发、基线即存在（stash 对照验证），非 task 包非本轮引入；
   建议另行排查（可能与 lock 或 phpstan 版本相关）。
2. 未修观察项 5 条（见 task-doc-audit-2.md §五），均有不修判断依据，供定稿取舍。
3. 任务书 ③ 中「编排池池化行为单测化」：fork 场景已有
   `TaskPoolWorkerForkTest`（真实 fork）与 `BeanstalkPoolE2eTest`（多端点×多 tube
   e2e）覆盖，纯单测化的 master 状态机（无 fork 模拟）本轮未新建——
   SlotPlanner 已是纯函数单测，master 主循环逻辑依赖真实 waitpid，单测化
   收益有限，维持现状。
