# 内部审核报告勘误索引（ERRATA）

`docs/reviews/` 下的报告是内部审核/修复的历史快照，**报告正文一律不改**（保留当时的结论、
测试数字与行号引用）。事实性笔误、被后续实现取代的结论、以及报告发布后完成的修复，统一登记
在本索引中。**后续新勘误统一追加到这里，不要再在历史报告正文里就地补注。**

判定基准日：2026-12-03（v0.9 @ 19587bf3）。

| 报告 | 结论/条目 | 状态 | 勘误或修复指向 |
|---|---|---|---|
| [audit-test-gaps-2026-12-01.md](audit-test-gaps-2026-12-01.md) | §八 验证行「Symfony 6.4.51/6.4.41」中的 **6.4.51** | 勘误（版本串号笔误，历史结论不变） | `symfony/runtime` 6.4 线实际最高 **v6.4.41**（packagist），6.4.51 不在该包中；实际验证用 6.4.41。修正见 [compatibility.md](../guide/compatibility.md)。既有勘误注原文已迁入本索引（见文末附录） |
| [archive/REVIEW_FIXES.md](archive/REVIEW_FIXES.md) | 高优先修复 #1：「添加 `isValidClassFile()` 校验文件内容、检测危险函数」 | 已被 v0.9 重构取代 | v0.9 的 `reflection/src/ReflectionNamespace.php` 已无 `isValidClassFile` 与危险函数检测；防护改为纯静态 AST 分析（不再动态加载执行，攻击面消除），sha256 哈希保留用于文件签名缓存键 |
| [archive/serializer-secret-key-guide.md](archive/serializer-secret-key-guide.md) | 「`KUIPER_SERIALIZER_SECRET` + HMAC 签名验证缓存数据完整性」机制 | 与 v0.9 实现不符 | `serializer/src/` 全目录无 `KUIPER_SERIALIZER_SECRET` / `hmac` / `secret` 相关实现，该机制未在 v0.9 落地 |
| [archive/web-module-review-r4.md](archive/web-module-review-r4.md) | 中优先：「IP 解析可能被欺骗，缺少可信代理配置」 | 建议已落地 | 可信代理已实现：`application.web.trusted_proxies` / `trusted_proxy_hops`（默认 1），见 `docs/modules/web/middleware.md`「反向代理部署」一节与 `web/src/middleware/RemoteAddress.php` |
| [archive/audit-undocumented.md](archive/audit-undocumented.md) | 最大缺口：「db/http/runtime/event/helper/console 六模块无模块文档」 | 缺口已补齐 | `docs/modules/` 现有 16 个模块目录（含 db、console、event、helper、http-client、runtime） |
| [archive/audit-undocumented.md](archive/audit-undocumented.md) | blocker：HttpClientFactory timeout 归一化（配 `timeout`+`connect_timeout` 时总超时被覆盖） | 已修复 | `http-client/src/HttpClientFactory.php` 中 `timeout` 与 `connect_timeout` 逐键独立归一化（`connect_timeout` 未配置时按 `timeout` 推导）；注释修正见 ab40e3a4 |
| [archive/audit-cache-logger-serializer.md](archive/audit-cache-logger-serializer.md) | blocker：文档示例 `env(..., false)` 触发 TypeError | 已修复（代码侧） | `helper/src/functions.php` 的 `env()` 第二参签名已放宽为 `bool\|int\|float\|string\|null`；logger 文档已如实标注 `root` 仅支持 5 个键（`docs/modules/logger/configuration.md` 的 warning 块） |
| [archive/audit-di-reflection.md](archive/audit-di-reflection.md) | blocker：`componentScanExclude()` 只接受 string，文档传数组 TypeError | 已修复（文档侧） | `docs/modules/di/component-scan.md` 已改为逐次调用传 string；代码签名保持 `componentScanExclude(string $namespace)`（`di/src/ContainerBuilder.php`） |
| [archive/audit-web-otel.md](archive/audit-web-otel.md) | web 文档示例使用不存在的 API（返回数组自动转 JSON、`#[RateLimit(limit:, window:)]` 等 12 条 blocker） | 已修复 | 文档已按 v0.9 现状改写（2e379bf7 迁入、28ecd786 改写文档站、1dafb20b 修正 8 处不符、bf9d47c5 修正与代码行为相反段落）：响应示例用 `$this->json()`，`#[RateLimit]` 仅 `priority` 参数并有 warning 说明；OTel 关闭时 `\Redis` Bean 无法解析已由 `OtelConfiguration` 的 `ConditionalOnProperty` 修复 |
| [archive/audit-rpc-resilience-swoole.md](archive/audit-rpc-resilience-swoole.md) | 协程测试嵌套 `Coroutine\run` 导致协程模式全量 Fatal | 已修复 | `tests/swoole/CoroutineTest.php` 已不存在，协程测试经治理后不再触发嵌套 `Coroutine\run` |

---

## 附录：既有勘误注原文（自 audit-test-gaps-2026-12-01.md 迁入）

> 版本串号勘误（2026-12-03 补注，历史结论不变）：上文「6.4.51」为当时文档笔误——`symfony/runtime`
> 6.4 线实际最高版本为 **v6.4.41**（packagist），6.4.51 不在该包中；实际验证用的是
> 6.4.41。修正见 [`compatibility.md`](../guide/compatibility.md#已知安全公告与不可用版本)。
