# TODO

<!--
格式约定：
- [ ] #<id>: **主题**（YYYY-MM-DD 姓名登记）：
- [x] #<id>: **主题**（YYYY-MM-DD 姓名登记；YYYY-MM-DD，姓名 执行）：

登记段用「日期 + 空格 + 姓名 + 登记」，执行段用「；日期 + 逗号 + 姓名 + 执行」。
未完成条目按登记日期倒序排列在「未完成」段，已完成条目移到「已完成」段。
-->

## 未完成

## 已完成

- [x] #1: **适配 v0.8 遗留包到 v0.9 并纳入全量测试**（2026-11-30 Ye Wenbin 登记；2026-11-30，Ye Wenbin 执行）：
  - 结论：确认 jsonrpc、tracing-client、metrics、rpc-registry、tars 五个包已废弃
    （功能分别由 v0.9 的 rpc 包 codec、otel 包、rpc 包 service discovery 内化），
    迁移的 16 个包对它们零引用，直接 `git rm` 删除并同步全部配置引用，
    require-dev 一并清理只为废弃包存在的依赖（opentracing、net_dns2、statsd、
    symfony/validator）；顺带修正根 composer.json 的 extra 结构
    （此前 configuration 少了 kuiper 一层，会导致自动装配清单失效）
  - 现状（2026-11-30 迁移时统计）：`jsonrpc`、`tars`、`metrics`、`tracing-client`、
    `rpc-registry` 五个包仍是 v0.8 代码，与 v0.9 的 di / rpc / swoole API 不兼容，
    共引用约 289 个 v0.9 中不存在的类（jsonrpc 64、tars 140、metrics 30、
    tracing-client 41、rpc-registry 14）
  - 典型断点：`kuiper\di\ContainerAwareInterface` / `ContainerAwareTrait`、
    `kuiper\di\attribute\ComponentTrait`、`kuiper\helper\Properties`、
    `kuiper\rpc\MiddlewareInterface`（v0.9 已迁至 `kuiper\rpc\middleware\`）、
    `kuiper\swoole\Application`
  - 现状处理：包代码保留原样，其 tests 暂未纳入 `phpunit.xml` 的 unit 套件
    （迁移时因 `Trait "kuiper\di\ContainerAwareTrait" not found` 直接 Fatal）
  - 需求：逐包适配到 v0.9 API，或确认功能已由 v0.9 的 `rpc` / `otel` 包覆盖后
    标记 deprecated 并归档；适配完成后把各包 tests 重新加入 phpunit.xml
  - 待定：`tars` 包 113 个文件、含完整 TARS 协议栈，是否值得迁移还是交给
    独立的 `kuiper-framework/tars` 仓库维护
