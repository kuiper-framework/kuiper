# CI 依赖策略与拆包仓独立测试（issue #13 条目 205）

日期：2026-12-03　基线：v0.9 @ 3bb5184c　分支：`ci/dependency-strategy-and-split-ci`（本地，未推送）

## 交付物

| 部分 | 文件 | 说明 |
|------|------|------|
| Part 1 | `.github/workflows/deps-weekly.yml` | 每周依赖升级巡检 workflow（已提交 de2f4621） |
| Part 2 | `tools/ci/split-repo/ci.yml.tmpl` | 拆包仓 CI workflow 模板（`{{PACKAGE}}` 占位符参数化） |
| Part 2 | `tools/ci/split-repo/packages.txt` | 16 包清单（与根 composer.json path repositories、tools/bin/split.sh 同源） |
| Part 2 | `tools/ci/split-repo/apply.sh` | 应用脚本：默认 dry-run、幂等、legacy 仓隔离，**未执行 apply** |
| Part 2 | `tools/ci/split-repo/README.md` | 用法、权限、owner 批准后的执行步骤 |

约束遵守：composer.lock 仍被 .gitignore（本次不改，取舍分析见下文）；未推送任何拆包仓；
未碰产品代码；分支留在本地未 push。

---

## Part 1：deps-weekly——把「追新依赖风险」从主 CI 剥离成固定信号

### 现状问题

主 CI（test.yml）每次跑 `composer update` 解析最新依赖。任何第三方包发新版都可能让主 CI
突然变红（本轮 aura/sqlquery 阻塞已踩过），且无法区分「代码问题」与「依赖升级引入的破坏」。

### 设计

- **触发**：`schedule: cron "0 3 * * 1"`（每周一 UTC 03:00，北京时间周一 11:00）+
  `workflow_dispatch` 手动触发。
- **内容**：`composer update` → `just verify`（内含 composer-json-fixer --check、
  phpstan、php-cs-fixer、phpunit unit+integration）。
- **services**：与主 CI 同构的 MySQL/PostgreSQL/Redis，集成用例真实执行
  （不带 service 的话 db/cache 集成层会漏探测）。
- **PHP 8.4 单版本**：巡检目的是探测「最新依赖是否破坏」，全版本兼容由主 CI 矩阵覆盖；
  不装 swoole——Swoole 用例由 SwooleHelper 守卫自动 skip，扩展编译波动不污染巡检信号
  （swoole 自身回归仍由主 CI swoole job 覆盖）。
- **失败信号增强**：失败时用 GITHUB_TOKEN 在本仓开/更新标题为
  「依赖升级失败（deps-weekly）」的 issue（附 run 链接、日期）；下次成功运行自动关闭
  （自动消警）。issue 步骤 `continue-on-error`：若组织限制了 workflow 默认 token 的
  issue 权限，巡检本身仍然有效（run 红灯即是信号），只是少一条 issue 记录。
- **生效条件**：schedule 只读取**默认分支**上的 workflow 定义，需合并进默认分支后
  定时任务才会启动；workflow_dispatch 在任意分支即可手动触发。
- **并发控制**：`concurrency: deps-weekly`，手动重跑不与定时 run 打架。

### 取舍分析：要不要提交 composer.lock

现状：`.gitignore` 忽略 `/composer.lock`，这是 owner 的既有决策——本节只做评估，供后续决策。

**方案 A：维持现状（不提交 lock）+ deps-weekly 巡检 —— 推荐**

- 动机侧：框架（library）仓库 CI 追新是特性而非缺陷——用户的工程各自有 lock，
  框架必须持续验证与最新依赖生态的兼容性，提前暴露 breaking change。
- deps-weekly 之后，「追新失败」不再打断主 CI，每周固定窗口集中处理，
  issue 自动开/关形成可追溯记录。
- 成本：依赖升级仍是隐式发生（每周 run），无 review 环节。

**方案 B：提交 lock**

- 收益：
  1. 主 CI 完全确定性——第三方发版不再打红主 CI，CI 红只意味着代码问题；
  2. 依赖变更进入 review diff，升级时机可控、可回滚；
  3. 集成测试环境可复现（本地与 CI 用同一组版本）。
- 成本/冲突：
  1. **与 gitignore 决策直接冲突**：等于推翻「框架 CI 追新」的设计意图，
     追新验证需要另一个不装 lock 的 job（即方案 A 的 deps-weekly 反而变成刚需）；
  2. **维护成本常驻**：任何依赖升级都要显式 `composer update` 并提交 lock，
     忘了升级会让框架长期跑在旧依赖上，与「追新」目标南辕北辙；
  3. **与 symfony 矩阵交互复杂**：主 CI 用 `--with=symfony/*:6.4.*|7.4.*` 动态钉版本，
     有了 lock 后 matrix 列与 lock 的关系要重新设计（每列各自解析还是共享 lock），
     复杂度上升明显。
- 若未来要改，步骤是：
  1. `.gitignore` 移除 `/composer.lock`；
  2. 生成 lock 并提交（首次带 `composer update` 生成）；
  3. 主 CI Install 步骤 `composer update` → `composer install`；
  4. deps-weekly 改名/保留为「依赖升级提案」job：跑 `composer update`，
     失败时开 issue（此时它从「巡检」变成「升级信号源」），成功时可选开 PR 提交新 lock；
  5. symfony 矩阵改用 lock + 每列 `composer update --with` 的混合策略需要专门设计。

**结论**：框架 monorepo 维持方案 A 合理；deps-weekly 已把方案 A 的主要缺点
（追新失败打断主 CI、无固定信号）补掉。方案 B 仅当「依赖升级需要强制 review 门禁」
成为需求时再启动，且第 4 步的 deps-weekly 改造是这个方案的前置依赖而非冲突项。

---

## Part 2：拆包仓独立测试——模板已备好，未执行推送

### 现状盘点（2026-12-03，gh api 实测）

**16 个拆包仓全部没有任何 GitHub Actions workflow**（`.github/workflows` 均为 404）。

默认分支分布：

| 默认分支 | 仓库 | 数量 |
|---------|------|-----|
| v0.9 | console、otel、runtime | 3 |
| v0.6 | cache、db、di、event、helper、http-client、logger、reflection、resilience、rpc、serializer、swoole、web | 13 |

**composer.json 现状**（抽查 rpc=v0.6 代 + console=v0.9 代）：

- 两个代际都**未设 minimum-stability / prefer-stable**（monorepo 根是 dev + prefer-stable）；
- v0.9 代相互依赖形如 `kuiper/di: ^0.9.4@RC`（内联 RC 稳定性）——
  这就是「当前 RC 稳定性需处理」的实证；v0.6 代是 `kuiper/*: ^0.6`；
- **require-dev 全空**：拆包仓没有 phpunit/phpstan，无法直接 `composer install` 后跑测试；
- **无 phpunit.xml(.dist)**（包根只有 composer.json/src/tests/.gitattributes/README）；
- 16 包全部自带 `tests/`（rpc 70 个测试文件最多，console 1 个最少；autoload-dev
  的 psr-4 tests/ 映射齐全，独立加载没有问题）。

### 模板设计（ci.yml.tmpl → apply.sh 渲染）

- PHP 矩阵 `8.2`（composer.json 下限）+ `8.4`（最新稳定线）；全版本兼容由 monorepo
  主 CI 覆盖，拆包仓保持轻量。
- services 与主 CI 同构（MySQL/PG/Redis），db/cache 集成用例真实执行。
- **稳定性放宽用环境变量而非改 composer.json**：`COMPOSER_MINIMUM_STABILITY=dev` +
  `COMPOSER_PREFER_STABLE=true`，与 monorepo 根语义一致，仓库自身文件不动。
- **PHPUnit 在 CI 内临时安装**：`composer require --dev phpunit/phpunit:^11.0
  --with-all-dependencies`（改动不提交），版本线与 monorepo 一致。
- 不装 swoole：Swoole 用例守卫自动 skip（与主 CI 无扩展列等价；swoole 包后续可单独加）。
- 无 `tests/` 的包打 notice 跳过（当前 16 包全有，防御性逻辑）。

### 已知风险：8 个包的测试写死了 monorepo 路径假设

`dirname(__DIR__, 2)` 在 monorepo 里指向仓库根（vendor 所在），拆包仓里指向仓库父目录
（不存在）→ require autoload 直接 fatal。实测影响面：

| 包 | `dirname(__DIR__, 2)` 文件数 | `../..` 相对路径文件数 |
|----|------------------------------|------------------------|
| cache | 1 | 0 |
| console | 1 | 0 |
| di | 2 | 1 |
| event | 3 | 0 |
| helper | 0 | 1 |
| logger | 0 | 3 |
| rpc | 0 | 3 |
| runtime | 1 | 0 |

其余 8 包（db、http-client、otel、reflection、resilience、serializer、swoole、web）干净。
**结论**：模板下发后第一批 v0.9 仓（console、runtime、otel）首跑预期 console/runtime
有失败，需小幅修复（改用 composer autoload 定位）后才能绿——属后续代码工作，
不阻塞模板下发，但 owner 应有预期。

### apply.sh 设计

- **默认 DRY-RUN**：不加 `--apply` 永远只读（gh api GET），只列计划。
- **幂等**：已存在 ci.yml 的仓跳过，`--force` 才覆盖（覆盖走 Contents API 带原 sha，
  防并发写冲突）——不会碰各仓手工维护的其他 workflow。
- **legacy 隔离**：默认分支非 `v0.9*` 的仓默认跳过（13 个 v0.6 仓 composer.json 是
  旧代结构：php `>=7.2.5`、依赖 `^0.6` 线，本模板的 8.2/8.4 矩阵与 dev 稳定性
  不适用），`--include-legacy` 显式解锁。
- **写入路径**：GitHub Contents API（PUT `.github/workflows/ci.yml`），提交到各仓
  **默认分支**（workflow 只在默认分支定义才会被 push/PR 触发）。
- **权限**：执行身份需对 `kuiper-framework/*` 有 contents:write（gh CLI 登录身份或
  org 级 PAT；monorepo 的 GITHUB_TOKEN 跨仓无效，不适用）。

### Dry-run 实测（2026-12-03，未写入任何仓库）

全量 16 包 dry-run 输出：13 个 v0.6 仓全部按预期 legacy 跳过，3 个 v0.9 仓
（console、otel、runtime）计划「创建 .github/workflows/ci.yml」，未写入任何仓库。
其中 reflection 首轮报「仓库不可达」（TLS 握手瞬时超时），单包复测正常
（v0.6 legacy 跳过）——脚本的失败路径（计入失败清单、exit 1）按设计工作。

### owner 批准后的操作步骤

1. 第一批（v0.9 线 3 仓）：`./ci/split-repo/apply.sh` 核对计划 →
   `./ci/split-repo/apply.sh --apply`；
2. 首跑观察 console/runtime 的路径假设失败，修复测试代码（小 PR）；
3. 第二批（13 个 v0.6 仓）：等 `BRANCH=v0.9` 推进/默认分支切换后，
   `./apply.sh --apply --include-legacy`——或对 v0.6 仓维持无 CI 现状
   （它们已是被取代的旧版本线）。

---

## 验证记录

- **actionlint 1.7.12**（本机原无，本次临时下载二进制）：
  `deps-weekly.yml` ✅、模板渲染产物（{{PACKAGE}}→console）✅、
  既有 `test.yml` 回归 ✅ 全部零告警。
- **apply.sh**：`bash -n` ✅（本机无 shellcheck，跳过）；
  dry-run 演示 ✅（单包 console + 全量 16 包，均未写入）。
- **just verify 全绿 ✅**：phpstan（level 9）/ php-cs-fixer / composer-json-fixer
  --check / phpunit 全链通过，4127 tests、11599 assertions、124 skipped
  （本机未起 DB/Redis 容器，集成用例守卫自动 skip 属预期路径）、exit 0。
- 期间修复的脚本缺陷：gh api 对 404 会把 JSON 错误体打到 stdout，
  存在性检查误把错误体当有效 sha（导致 console 误报「已存在」）——
  已改为 grep 白名单（40 位十六进制 / 合法分支名字符）过滤。

## 未做事项（按约束）

- 分支未 push，两笔 commit 留在本地；
- 未对任何拆包仓执行 apply/推送；
- 未修改 .gitignore / composer.lock 政策（仅评估）。

---

## 决策记录（2026-12-04，TODO #33）

**决策**：composer.lock 提交政策**维持现状**——lock 不入库、主 CI 每次
`composer update` 解析最新依赖、deps-weekly 作为定期升级的固定信号兜底
（即上文「方案 A」）。本决策由 owner 于 2026-12-04 依据上文取舍分析拍板。

**理由**：

1. **monorepo 持续测最新依赖组合是框架的核心价值**：用户工程各有自己的
   lock 保证可复现，框架层必须持续验证与最新依赖生态的兼容性，
   上游 breaking change 应该在框架 CI 提前暴露而不是延迟到用户侧爆发；
2. **提交 lock 会掩盖上游破坏**：CI 绿只说明「锁定组合没坏」，追新探测失效，
   与框架仓库的定位相反；
3. **deps-weekly 已覆盖定期 update 场景**：每周固定窗口 update + verify，
   失败自动开/更新 issue、成功自动消警——「追新失败打断主 CI、无固定信号」
   这一方案 A 的主要缺点已被补掉；
4. **提交 lock 的维护成本大于收益**（见上文方案 B 分析）：任何依赖升级都要
   显式 `composer update` 并提交，忘更则框架长期跑在旧依赖上；与 symfony
   双列矩阵的 lock 交互需要专门重新设计；锁定带来的确定性收益
   在框架仓库场景价值有限。

**重评触发条件**：当「依赖升级需要强制 review 门禁」成为需求（多人协作、
安全合规等）时再启动方案 B 改造；届时按上文迁移步骤执行，
deps-weekly 改造为「升级信号源」是前置依赖而非冲突项。

TODO #33 已按本决策关闭（见 docs/TODO.md 对应条目标注）。
