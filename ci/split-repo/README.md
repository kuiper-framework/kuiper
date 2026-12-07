# split-repo CI 模板与应用脚本

给 `kuiper-framework/*` 17 个拆包仓批量下发独立 CI（`.github/workflows/ci.yml`）的工具集。
**本目录只准备模板与脚本，不自动执行任何推送**——实际写入需 owner 批准后手动运行。

## 文件

| 文件 | 用途 |
|------|------|
| `ci.yml.tmpl` | workflow 模板，`{{PACKAGE}}` 占位符由 apply.sh 渲染时替换为实际包名 |
| `packages.txt` | 拆包仓清单（与根 composer.json 的 path repositories、bin/split.sh 同源） |
| `apply.sh` | 应用脚本：遍历包清单，检查/创建各拆包仓的 ci.yml（幂等） |

## 模板要点（ci.yml.tmpl）

- 触发：push / pull_request；concurrency 取消同分支旧 run
- PHP 矩阵 `8.2`（支持下限）+ `8.4`（最新稳定线）；全版本兼容由 monorepo 主 CI 覆盖
- MySQL/PostgreSQL/Redis service 与 monorepo 主 CI 同构，db/cache 集成用例真实执行
- 不装 swoole：Swoole 用例由 SwooleHelper 守卫自动 skip
- 稳定性：`COMPOSER_MINIMUM_STABILITY=dev` + `COMPOSER_PREFER_STABLE=true`
  环境变量放宽（拆包仓 composer.json 大多未设 minimum-stability，而 v0.9 线
  相互依赖是 `^0.9.4@RC` 形式），不改仓库自身 composer.json
- PHPUnit：拆包仓 require-dev 未声明 phpunit，CI 内临时
  `composer require --dev phpunit/phpunit:^11.0`（改动不提交），与 monorepo 同线
- 无 `tests/` 目录的包打 notice 跳过（当前 17 包全有测试，此为防御性逻辑）
- 模板无 beanstalkd service：task 包的 beanstalkd 驱动用例在拆包仓仍整类 skip
  （monorepo 主 CI `test.yml` / `coverage.yml` 已加 beanstalkd service 覆盖）；
  要在拆包仓也覆盖需改模板并 `--force` 重下发全部包，属另行决策

## 用法

```bash
# 1. 永远先 dry-run（默认模式，只读 API、只列计划，不写任何仓库）
./apply.sh

# 2. 只看某个包的计划
./apply.sh --package console

# 3. owner 批准后，先只处理默认分支为 v0.9 的仓（legacy 仓默认跳过）
./apply.sh --apply

# 4. 需要覆盖 v0.6 老仓时显式加开关
./apply.sh --apply --include-legacy

# 5. 模板更新后强制覆盖已存在的 ci.yml
./apply.sh --apply --force
```

## 所需权限

- 执行身份：gh CLI 已登录、且对 `kuiper-framework/*` 各拆包仓有 **contents:write**
  （org 级 PAT 或 owner 身份）。monorepo 的 GITHUB_TOKEN 对其他仓库无效，不能用。
- 写入方式：GitHub Contents API（PUT `.github/workflows/ci.yml`），提交到各仓**默认分支**
  （workflow 只有在默认分支上定义，push/PR 触发才会生效）。

### SPLIT_TOKEN 权限范围（TODO #21 治理记录，2026-12-04）

Split & Release（`.github/workflows/split-release.yml`）使用的 org secret
`SPLIT_TOKEN` 当前是 **org 级 PAT，对 `kuiper-framework` 全部仓库（monorepo +
17 个拆包仓，含 legacy 老仓）拥有 contents:write**，作用域显著宽于单次发布所需。

- **为什么宽**：一个 token 服务 split.sh 的逐仓跨仓 push；org secret 全仓共享，
  无法在 secret 层面按仓收窄。
- **风险敞口**：token 泄露 = 全部仓库的历史分支 / tag 可被改写、强推。
  现有缓解：workflow 内已 `add-mask` 防日志泄露（Configure git auth 步骤），
  但 token 本体权限未收窄。
- **最小化建议**（不改既有发布架构，下次 token 轮换 / 团队扩大时执行）：
  1. 换 **fine-grained PAT**：Repository access 限定 `kuiper-framework` org
     并显式勾选拆包仓清单（不给 all repositories），Permissions 仅
     Contents: Read and write，设置过期时间（如 90 天）并纳入轮换节奏；
  2. 「每仓单独建 token」需把 split-release 改造为逐仓 secret 映射（一个 run
     推 17 仓要传 17 个 token），复杂度高，仅当 org 级 fine-grained 方案
     不可用时再考虑；
  3. 纵深防御：各拆包仓启用分支保护（禁 force push、保护 tag），即使 token
     泄露也无法改写已发布历史——与 TODO #22（分支保护评估）联动。
- 本目录 `apply.sh` 的执行身份与 SPLIT_TOKEN 无关（见上方「所需权限」），
  同样建议使用限定仓库清单的 fine-grained PAT，而非 org 全域 token。

## 执行建议（owner 批准后的操作步骤）

1. **第一批：v0.9 线仓**（默认分支已是 v0.9：console、otel、runtime）
   `./apply.sh` 确认计划 → `./apply.sh --apply`
2. **第二批：其余 13 个 v0.6 仓**——等版本分支推进（`BRANCH=v0.9` 推送 / 默认分支
   切到 v0.9）之后再 `./apply.sh --apply --include-legacy`。
   v0.6 仓 composer.json 是旧代结构（php `>=7.2.5`、依赖 `^0.6` 线），
   本模板的 8.2/8.4 矩阵与 dev 稳定性设置不适用，直接套用大概率红。
3. 首跑观察：console、di、event、cache、helper、logger、rpc、runtime 八个包的
   部分测试写死了 monorepo 路径假设（`dirname(__DIR__, 2)` 指向根 vendor 或
   `../../` 相对路径），在拆包仓会找不到文件而失败——需要小修复（改用 composer
   autoload 定位）后才能绿，属后续代码工作，不阻塞本模板下发。
4. task 仓（2026-12-08 本地模拟拆包仓 CI，模板原样下发）首跑会红，三类原因
   均为包侧问题、非模板问题（详见 docs/TODO.md #62）：
   - `composer install` 被 symfony/runtime 插件拦截（task/composer.json 缺
     `config.allow-plugins`，runtime / rpc 包都有声明）；
   - db 驱动用例引用 `kuiper\db\Connection`，但 kuiper/db 只在 suggest、不在
     require-dev，模板又注入了 MySQL 凭据 → 37 个 `Class not found`；
   - e2e 用例 `dirname(__DIR__, 3)` 假设 monorepo 目录深度，在拆包仓指到仓库外。
   同样属后续代码工作，不阻塞模板下发。

## 幂等与安全设计

- 默认 dry-run：不加 `--apply` 永远只读。
- 已存在 ci.yml 的仓自动跳过（`--force` 才覆盖），不会覆盖各仓手工维护的 workflow。
- legacy 仓默认跳过（`--include-legacy` 才处理），防止模板误套旧结构。
- 覆盖更新走 Contents API 带原文件 sha，避免并发写冲突。
