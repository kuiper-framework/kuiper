# 文档站版本化策略评估（TODO #39）

日期：2026-12-04　基线：v0.9 @ f59b3216　分支：`docs/versioning-assessment`（本地，未推送）

**结论先行**：推荐 **方案 D（快照式发布——仅在发版 tag 时部署站点）**，一行触发改动即可在
0.10 开发开始前结构性关闭「开发期文档覆盖 stable」的窗口；同时预留向方案 B（版本选择器）
演进的无冲突路径。**方案 D 属 owner 决策项，本报告只落地低成本部分**（见「已落地」）。

## 现状（2026-12-04 实测）

### 部署链路

```
push v0.9（paths: docs/**）→ docs-deploy.yml 在本仓构建 VitePress
  → 产物全量覆盖 kuiper-framework.github.io 的 main 分支
  → 该仓 Pages 为 legacy 分支模式（build_type=legacy, source main:/，gh api 实测）→ 推送即发布
```

| 项 | 实测结果 |
|---|---|
| 站点形态 | 单版本：根路径即唯一文档，无版本目录、无切换器 |
| 当前版本 | **v0.9.4 正式版（2026-12-04 tag）**，此前 RC1~RC5；0.10 开发尚未开始——正是决策窗口 |
| 发布节奏 | 发版窗口 + 若干 RC |
| docs 与拆包关系 | `docs/` 不在 split-release.yml 的 paths 中，**不参与 Split & Release**，文档只活在 monorepo |
| 0.8 legacy | 旧仓 `wenbinye/kuiper` archived+public，`v0.8/docs`（docsify）可浏览；站首页与 README 已有指引（TODO #40 已落地） |

### 问题确认

0.10 开发开始后，文档改动合并进开发分支即触发部署，**stable 站点被开发中文档覆盖**：
读者看不到与 v0.9.x 对应的文档，也无法选版本。此外本次核实发现链路上三处既有不一致：

1. `docs/index.md`「文档维护」小节描述的 **Sync Docs 流程已过时**——实际是本仓
   docs-deploy.yml 构建后推 dist，不存在 Sync Docs workflow（已顺手修正）；
2. Pages 目标仓遗留 `.github/workflows/deploy.yml`（在 Pages 仓自身 `npm ci` 构建）
   **每次触发必失败**——仓内只有 dist 产物没有 package.json，且 Pages 实际走 legacy
   分支模式，该 workflow 纯属历史残留，每次文档发布都产生一次红色运行（跨仓操作，留 owner）；
3. `editLink` 指向不存在的 `main` 分支（默认分支是 v0.9），「在 GitHub 上编辑此页」
   全站 404（已顺手修复）。

## 方案对比

### 方案 A：冻结窗口约定（纯流程）

- **机制**：约定 0.10 开发期站点冻结在 0.9.4 文档。两个子变体：
  - **A1 纯冻结**：一次性改 docs-deploy.yml 删掉 push 触发（或 paths），开发期文档照常
    合并进开发分支但不上站；发版窗口用 workflow_dispatch（已存在）手动出站。
  - **A2 冻结 + /dev/ 子路径**：在 A1 基础上，开发分支的 docs 以 `base: '/dev/'` 构建到
    站点子路径，stable 根路径不动。CI 需双 checkout（stable ref + dev ref）分别构建合并。
- **站点结构**：A1 不变；A2 根 = stable、`/dev/` = 开发快照。
- **发布流程变化**：A1 靠「记得手动触发」——事件变成人为动作；A2 dev 随 push 自动、
  stable 只在发版窗口。
- **维护成本**：A1 极低但**全部押在纪律与记忆上**——忘恢复/忘触发则站点静默过期；
  A2 中低（一次 workflow 改造 + base 处理）。
- **读者体验**：A1 stable 始终正确但无 dev 可见性；A2 兼顾。
- **迁移代价**：零（A1）/低（A2）。
- **链路影响**：docs-deploy.yml 改一次；Split & Release、Pages 仓、0.8 指引均不变。

### 方案 B：stable/dev 双版本目录 + 版本选择器

- **机制**：VitePress **无内建版本化**（vuejs/vitepress#109 多年 open）。实现路径：
  CI checkout 两个 ref（stable 分支 + 开发分支），各以不同 `base` 构建
  （`'/'` 与 `'/dev/'`），dist 合并为一个站点；版本切换器用 nav 下拉（零自定义主题代码）
  或第三方插件（viteplus/versions、vitepress-theme-default-plus，社区维护度一般）。
  跨版本深链映射需自写路径重写脚本，否则切版本只能落到对方首页。
- **站点结构**：根 = stable、`/dev/` = dev；未来每发新 minor 还要决策「旧 stable 归档到
  `/0.9/` 还是直接丢弃」。
- **发布流程变化**：dev 构建随 push；stable 随 tag；每次发版多一步归档决策。
- **维护成本**：一次性 CI 改造中等；**持续维护**包括切换器、双构建时长、归档策略、
  死链检查跨版本隔离。
- **读者体验**：最好——随时可切版本（对该需求真实存在的读者群而言）。
- **迁移代价**：低-中（当前单版本天然成为根版本）。
- **链路影响**：docs-deploy.yml 重写（双 job + 合并产物）；Split & Release、Pages 仓、
  0.8 指引不变。

### 方案 C：拆站（stable 站 + dev 站两个仓库/Pages）

- **机制**：stable 站保持 kuiper-framework.github.io（org 主站）；dev 文档独立建仓走
  project Pages（URL 固定为 `kuiper-framework.github.io/<仓库名>/`），两套 workflow、
  两套 deploy key/secret、两份 VitePress 配置。
- **站点结构**：两站完全隔离，跨版本切换 = 跨站跳转。
- **发布流程变化**：互不影响、独立节奏。
- **维护成本**：新仓 + secret + 流水线翻倍；两份配置漂移风险长期存在。
- **读者体验**：割裂；与 B 相同的可见性收益但形态更散。
- **迁移代价**：中（建仓、迁 secret、双流水线调试）。
- **链路影响**：docs-deploy 拆两份；Pages 仓多一个兄弟仓；Split & Release、0.8 指引不变。

### 方案 D：快照式发布（仅发版 tag 时部署）

- **机制**：docs-deploy.yml 触发从 `push: branches [v0.9] + paths docs/**` 改为
  `push: tags ['v*']`（保留 workflow_dispatch 作为热修通道）。站点内容 = **最近一次
  tag commit 的文档快照**，与发布出去的代码严格同 commit。开发期 push 完全不上站——
  保护窗口是**结构性的**（由触发器保证，不靠任何约定或记忆）。
- **站点结构**：保持单版本（最新 tag 的文档即站点）。无新目录、无切换器、无新仓。
- **发布流程变化**：文档发布节奏 = 代码发布节奏。RC1~RCN 每轮带文档快照（五轮 RC 期间
  文档演进可见），正式版覆盖为 stable；发版窗口外文档改动积累在分支里，随下个 tag 出站。
- **维护成本**：极低——一次一行触发改动；且 tag 匹配 `v*` 全版本，**顺手消除**
  「每开新 minor 要记得改 workflow 触发分支列表」这一既有维护点（split-release.yml
  仍有此点，与文档无关）。
- **读者体验**：stable 读者始终看到「与最新发布版一致」的文档；代价是 typo/勘误类
  改动延迟到下个 tag（热修可 workflow_dispatch 立即出站）。
- **迁移代价**：一行。
- **链路影响**：docs-deploy.yml 一行；Split & Release 不变且**天然对齐**——同一 tag
  事件触发拆包与文档快照；Pages 仓不变；0.8 指引不变。

### 对比总表

| 维度 | A1 冻结 | A2 冻结+/dev/ | B 双版本+切换器 | C 拆站 | D 快照式 |
|---|---|---|---|---|---|
| 0.10 开发期 stable 保护 | 靠纪律 | 结构性 | 结构性 | 结构性 | **结构性** |
| 站点结构变化 | 无 | +/dev/ | +/dev/（+未来归档） | 两站 | 无 |
| docs-deploy.yml 改动 | 一次 | 中等 | 重写 | 拆两份 | **一行** |
| 持续维护成本 | 低（易静默失效） | 中 | 中高 | 高 | **极低** |
| dev 文档可见性 | 无 | 有 | 有 | 有 | 无 |
| 读者版本选择 | 无 | 无 | **有** | 有（跨站） | 无 |
| 文档↔发布代码一致性 | 窗口内漂移 | dev 漂移、stable 齐 | dev 漂移、stable 齐 | 同 B | **严格同 commit** |
| 迁移代价 | 零 | 低 | 低-中 | 中 | **一行** |

### 对现有链路的影响（逐项）

| 链路环节 | A1/A2 | B | C | D |
|---|---|---|---|---|
| docs-deploy.yml | 删 push 触发 / 加双构建 | 重写为双 ref 构建合并 | 拆成两份 | 触发改 `tags: ['v*']` |
| Split & Release（拆包带文档？） | 不影响（docs 从不参与拆包） | 同左 | 同左 | 不影响；同 tag 事件天然对齐 |
| kuiper-framework.github.io | 不变 | 不变（单仓多目录） | 新增兄弟仓 | 不变 |
| 0.8 legacy 指引 | 不变 | 不变 | 不变 | 不变 |

## 推荐：方案 D，预留向 B 演进

1. **单人 + AI worker 维护**：AI worker 改 docs/ 时不会自觉遵守冻结约定（约定对
   每个新会话都需要重新生效），靠纪律的 A1 在 AI 密集工作流里最易静默失效；
   D 的保护由 workflow 触发器保证，worker 行为无需改变。
2. **0.9 系列尚未被外部采用**：版本选择器目前没有真实读者，B/C 的持续维护成本
   服务于一个不存在的需求；单版本「最新发布版文档」已是当前读者群的正确形态。
3. **发布节奏天然同频**：「发版窗口 + 若干 RC」意味着文档本来就在 RC 轮次里演进，
   tag 触发让文档出站节奏与之一致，无需发明新流程。
4. **一致性反而提升**：现状 push 即部署，存在「文档领先于已发布代码」的窗口；
   D 保证站点内容与最新 tag 同 commit。
5. **演进路径无冲突**：日后出现真实需求再升级——0.10 开发中期若需要「开发中文档
   可见」，在同一 workflow 上加 `/dev/` 子路径构建（吸收 A2）；外部采用扩大后升级
   为 B（D 的 tag=发布点语义正是 B 的 stable 构建触发）。D 不与任何演进方向冲突。

### 采纳 D 的实施步骤（owner 决策后）

1. docs-deploy.yml：`on.push` 改为 `tags: ['v*']`（删 branches/paths），保留
   `workflow_dispatch`；concurrency 与发布步骤不动；
2. 下一轮 RC 推送时实测 tag 触发一次（首个 RC 即验证）；
3. （跨仓，需 owner）删除 kuiper-framework.github.io 仓的遗留
   `.github/workflows/deploy.yml`，消除每次发布伴生的红色运行；
4. `docs/index.md`「文档维护」小节随之改为 tag 触发描述（本次已先修正为当前实际流程）；
5. 热修通道使用说明写进该 workflow 注释：发版窗口外的文档勘误用 workflow_dispatch
   从 v0.9 最新 commit 出站。

### 重评触发条件（满足任一即重评，升 A2/B）

1. 首批真实外部使用者出现（需要版本选择与历史版本）；
2. 0.10 开发期「开发中文档可见」成为实际需求（文档大量新增/重构且外部在跟进度）；
3. 热修 workflow_dispatch 使用频率高到说明单版本快照不再够用。

## 已落地（低成本部分，本分支）

- `docs/index.md`：正文顶部加版本状态提示（当前对应 v0.9.4 stable + 0.8 归档指引前置）；
  「文档维护」小节修正为当前实际链路（去除过时的 Sync Docs 描述）；
- `docs/.vitepress/config.ts`：editLink `main` → `v0.9`（修复全站「编辑此页」404）；
- 根 `README.md`：Documentation 小节加当前文档版本状态行；
- 本报告 + `docs/reviews/README.md` 索引行 + TODO #39 勾选。

**留 owner 决策**：方案选择（D 及其实施步骤）、Pages 仓遗留 deploy.yml 清理。
