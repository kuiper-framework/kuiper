# split-repo CI 模板与应用脚本

给 `kuiper-framework/*` 16 个拆包仓批量下发独立 CI（`.github/workflows/ci.yml`）的工具集。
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
- 无 `tests/` 目录的包打 notice 跳过（当前 16 包全有测试，此为防御性逻辑）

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

## 幂等与安全设计

- 默认 dry-run：不加 `--apply` 永远只读。
- 已存在 ci.yml 的仓自动跳过（`--force` 才覆盖），不会覆盖各仓手工维护的 workflow。
- legacy 仓默认跳过（`--include-legacy` 才处理），防止模板误套旧结构。
- 覆盖更新走 Contents API 带原文件 sha，避免并发写冲突。
