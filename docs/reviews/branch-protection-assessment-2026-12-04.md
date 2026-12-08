# 分支保护规则评估（TODO #22）

日期：2026-12-04　仓库：`kuiper-framework/kuiper`　分支：`ci/security-and-coverage`（本地，未推送）

## 现状（2026-12-04 实测）

- 默认分支为 `v0.9`；`GET /repos/kuiper-framework/kuiper/branches/v0.9/protection`
  → 404 `Branch not protected`：**默认分支无任何保护规则**。
- tag / release 由维护者直接 push（Split & Release 的拆包仓 tag 由
  SPLIT_TOKEN 的 bot 身份推送，monorepo 侧由维护者手工推送）。
- 工作流程：单人维护（Ye Wenbin）+ Orca worker 并行开发——worker 在本地
  worktree 分支上工作，**不直接 push**，分支合并入 v0.9 由维护者掌控
  （v0.9 log 的 🔀 merge commit 模式可证）；push 前有 `just verify` 本地全量
  验证惯例，主 CI 在 push 后全量回归。

## 风险评估

| 风险 | 现状暴露面 | 评估 |
|------|-----------|------|
| 未经测试的代码直接进默认分支 | push 者 = 维护者本人（worker 不 push） | 低：本地 verify + push 后主 CI 兜底 |
| force push 改写历史 | 无保护，但单人流程无对抗场景 | 低：误操作概率随操作量线性，无外部贡献者 |
| 分支/tag 误删 | 无保护 | 低：同上，且 reflog / 远端 fork 可恢复 |
| token 泄露后强推拆包仓 | SPLIT_TOKEN 全仓 contents:write（见 `tools/ci/split-repo/README.md` TODO #21 记录） | 中：真实敞口，缓解靠 token 最小化与拆包仓分支保护 |

## 结论：暂不启用

保护规则的收益（防误操作、强制 review）在「单人维护 + worker 本地分支」流程下
接近零——唯一的 push 主体就是规则的设置者本人；而保护规则的摩擦成本
（所有变更强制走 PR + 等 CI 再合并）对单人工作流是纯开销。**先记录决策，
不启用任何分支保护。**

## 重评触发条件（满足任一即重评）

1. 第二位维护者或外部贡献者出现（需要 review 门禁）；
2. 仓库面向社区接受外部 PR；
3. 发生一次真实事故（误删、force push 丢提交、tag 被改写）；
4. 拆包仓进入活跃维护（SPLIT_TOKEN 泄露的纵深防御需要拆包仓侧保护）。

## 届时建议的最小规则集（供未来直接采用）

- 默认分支 `v0.9`：Require a pull request before merging（0 approvals 起步，
  只强制 PR 载体与 CI 关联）＋ 禁 force push ＋ 禁删除 ＋
  Require status checks：CI 的 test / swoole job；
- tag：ruleset 保护 `v*` 模式（不可创建后改写 / 删除，发布仍可由维护者创建）；
- 拆包仓：仅禁 force push + tag 保护（不动 PR 要求，避免阻塞自动发布）。
