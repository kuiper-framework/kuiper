# docs/reviews —— 内部审核报告归档

本目录存放 kuiper v0.9 开发过程中的内部审核/修复报告。这些文件**不进入文档站**
（VitePress 配置 `srcExclude: ['reviews/**', …]` 覆盖本目录及其子目录）。

## 目录结构

| 路径 | 说明 |
|---|---|
| `ERRATA.md` | **勘误与修复指向索引**——唯一权威位置，新勘误统一追加到这里 |
| `audit-test-gaps-2026-12-01.md` | 仍然有效：补测发现的源码缺陷清单，大部分条目仍待决策 |
| `symfony-runtime.md` | 仍然有效：Symfony Runtime 用户参考文档（`symfony/runtime` 为真实依赖） |
| `ci-dependency-strategy-2026-12-03.md` | 仍然有效：deps-weekly 依赖巡检与拆包仓 CI 模板交付报告（issue #13 条目 205；composer.lock 取舍分析供后续决策） |
| `docs-versioning-2026-12-04.md` | 仍然有效：文档站版本化策略评估（TODO #39；四方案对比，推荐方案 D 快照式 tag 触发发布，待 owner 决策） |
| `archive/` | 已修复或已过时的历史报告（`git mv` 迁入，历史可追溯） |

## archive/ 清单与状态判定

判定基准日：2026-12-03（v0.9 @ 19587bf3）。状态三类：
**已修复**（结论已被后续修复覆盖，附指向）、**已过时**（被后续架构/文档取代）、
**仍然有效**（不归档，留在本目录根）。逐份核对的详细指向见 [ERRATA.md](ERRATA.md)。

### 已修复（修复/合入已确认）

| 报告 | 类型 | 判定依据 |
|---|---|---|
| `fix-swoole-worker-rpc-404.md` | 缺陷修复报告 | 修复 commit b593263c 已是 v0.9 祖先（`git merge-base --is-ancestor` 确认） |
| `fix-rpc-access-log.md` | 缺口修复报告 | `access_log_include_rpc` 已在 `web/src/WebConfiguration.php` 与文档中；v0.9 又演进为语义层 `rpc-access.log` 默认启用（893954ec） |
| `audit-cache-logger-serializer.md` | 模块审核快照（2026-11-29，基线 9758e2e0） | 抽查 blocker 均已修复：`ContainerBuilder::build(__DIR__)` 文档残留为 0；`env()` 签名已接受 bool 默认值；logger `root.handlers` 文档已如实化 |
| `audit-di-reflection.md` | 模块审核快照（2026-11-29） | 抽查 blocker 均已修复：`componentScanExclude` 文档改为逐次调用；文档已改用 `getParameterTypes()` |
| `audit-rpc-resilience-swoole.md` | 模块审核快照（2026-11-29） | 抽查条目已处理：`tests/swoole/CoroutineTest.php` 已移除（协程嵌套 `Coroutine\run` Fatal 隐患消除）；`docs/modules/swoole` 示例已改写 |
| `audit-web-otel.md` | 模块审核快照（2026-11-29） | web 文档假 API 已批量改写（`$this->json()`、`mapping:` 参数、warning 注记）；OTel 关闭时 `\Redis` Bean 已由 `ConditionalOnProperty` 修复 |
| `audit-undocumented.md` | 模块审核快照（2026-11-29） | 六模块文档缺口已补齐（`docs/modules/` 现 16 个模块）；http-client timeout 归一化已修复 |
| `ATTRIBUTE_SUPPORT_COMPLETE.md` | 实现总结（2026-01-20） | `reflection/src/ReflectionAttributeInterface.php` 等实现均已落地于 v0.9 |
| `FILE_CACHE_IMPLEMENTATION.md` | 实现总结 | `cache/src/stash/driver/FileDriver.php` 已落地于 v0.9 |
| `REVIEW_FIXES.md` | 修复总结（2026-01-14） | 所列修复已合入；`isValidClassFile` 后被 v0.9 静态分析重构取代（见 ERRATA） |

### 已过时（被后续取代）

| 报告 | 类型 | 被什么取代 |
|---|---|---|
| `reflection-code-review.md` | AI 审查报告（2025-01-16） | 所列问题由 `archive/REVIEW_FIXES.md`（2026-01-14）修复，防护方案再经 v0.9 静态分析重构 |
| `reflection-namespace-static.md` | 实施计划 | 核心目标已实现（文件头部有 2026-11-30 落地状态核对注：`StaticClassAnalyzer` 已实现但路径不同） |
| `serializer-improvement.md` | 实施计划 | 部分落地（文件头部有 2026-11-30 落地状态核对注：`CompilerCache` 未独立成类等） |
| `serializer-secret-key-guide.md` | 配置指南 | 描述的 `KUIPER_SERIALIZER_SECRET` + HMAC 机制未在 v0.9 代码中存在（见 ERRATA） |
| `web-module-review-r3.md` | 审查 + 实施计划 | 报告自述 CRITICAL 已全部修复；速率限制已实现（`web/src/ratelimit/`、`web/src/attribute/RateLimit.php`） |
| `web-module-review-r4.md` | 审查报告（2026-02-06） | 主要建议已落地：可信代理（`trusted_proxies`/`trusted_proxy_hops`）、速率限制并发实现 |
| `plans/`（整目录 7 份） | 旧审查/计划/完成报告（2026-01 时期） | `001-cache` status: completed 并由完成报告落实；`002-logger`/`004-swoole`/`005-reflection` 为 2026-01 审查快照，问题随后续修复解决；`003-helper` 为未执行的审查计划（helper 模块审核后由 audit-undocumented 覆盖）；`004-swoole` 及各 PHASE 头部已有「快照说明」（SimplePool 已不存在） |
| `swoole/`（整目录 4 份） | PHASE 1–4 完成总结（2025-01-14） | 所述修复已合入；`SimplePool` 已被 v0.9 的 `DefaultConnectionPool`/`SingleConnectionPool` 取代（各文件头部已有快照说明） |

## 维护约定

1. 历史报告**正文一律不改**；发现事实性错误只登记到 [ERRATA.md](ERRATA.md)。
2. 新的审核报告完成后，按上述三类判定：已修复/已过时的移入 `archive/`（用 `git mv`），仍然有效的留在本目录根，并在本 README 登记。
3. 站点构建不受本目录影响：`srcExclude: ['reviews/**']` 已覆盖子目录。
