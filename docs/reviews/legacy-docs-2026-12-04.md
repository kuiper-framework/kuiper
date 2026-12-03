# 0.8 旧文档去向评估 — 2026-12-04

对应 `docs/TODO.md` #40：dev 环境仍有一批 kuiper 0.8 服务在跑，而 0.8 没有任何
可访问的文档。本记录核实旧文档现状，并落地最低成本的去向指引。

## 现状核实（2026-12-04，gh api / curl 实测）

| 项 | 实测结果 |
|---|---|
| 旧仓 `wenbinye/kuiper` | **archived: true，public: false→公开可访问**（GitHub 私仓转归档后保持只读公开） |
| 旧仓 v0.8 分支 `docs/` | docsify 格式（`index.html` + `_sidebar.md` + 各模块 md），内容完整 |
| 原在线文档站 kuiper.wiki | **已下线**（curl 000，DNS/连接失败） |
| 旧仓 GitHub Pages | `has_pages: false`（从未在 Pages 上发布 docsify） |
| 旧仓 README（v0.8） | 指向 https://kuiper.wiki —— 死链 |

结论：0.8 文档**内容仍在**（旧仓 v0.8 分支），只是没有在线站点；
旧的指路牌（README 与 kuiper.wiki）已失效。

## 方案对比

| 方案 | 成本 | 说明 |
|---|---|---|
| **A. 站首页 / README 加一行指引（已落地）** | 极低 | 指向 GitHub 上的旧仓 v0.8/docs，可直接浏览 md |
| B. 旧仓开启 GitHub Pages 跑 docsify | 低 | 需在旧仓开 Pages（跨仓操作 + 授权），archived 仓仍可开；效果最好（真实文档站） |
| C. 0.8 文档迁入本站 /legacy/ 路径 | 中高 | docsify → VitePress 内容改造 + 与 0.9 文档的死链隔离；待 0.8 服务下线后无必要 |

选 A：先恢复「找得到文档」；若 0.8 服务长期存活、调研需求大，owner 可再评估 B
（一行 Pages 配置即可，无需改内容）。

## 已落地

- `docs/index.md` 文档导航：新增「v0.8 及更早版本文档」条目（标注只读归档、
  kuiper.wiki 已下线）；
- 根 `README.md` Documentation 小节：新增 v0.8 archived 文档说明；
- 指引 URL：https://github.com/wenbinye/kuiper/tree/v0.8/docs （curl 200 实测可达）。
