# 贡献指南（CONTRIBUTING）

感谢考虑为 Kuiper Framework 做贡献。本文件汇总本地环境、常用命令、分支与发版约定、
测试约定与 AI 协作约定的**入口**——各主题的细节以文中引用的源文件为准，不在本文复制。

## 本地环境

| 项 | 要求 | 说明 |
|---|---|---|
| PHP | **8.2+** | 见[版本兼容矩阵](guide/compatibility.md)；8.0 / 8.1 不可用 |
| 必需扩展 | `ext-json`、`ext-pcntl`、`ext-pdo`、`ext-posix` | 见 compatibility.md 第六节 |
| 可选扩展 | `ext-redis`（cache L3）、`ext-swoole`（SERVER_MODE=swoole / 协程） | 无扩展时相关用例自动 skip |
| Composer | 2.x | 仓库无 `composer.lock`（见下文「依赖策略」），首次安装直接 `composer install` |
| just | 任意近期版本 | `just` / `just --list` 查看全部任务（`Justfile` 是唯一入口清单） |

```bash
composer install        # 安装依赖并生成 autoload
just                    # 列出全部任务
```

## 常用命令

`Justfile` 与根 `composer.json` 的 scripts 一一对应，日常用 `just`：

| 命令 | 作用 |
|---|---|
| `just test` | 全量测试（lint + phpunit），等价 `composer test` |
| `just test-unit` / `just test-integration` | 只跑单元 / 集成套件 |
| `just test-integration-local` | 一键起本地 DB/Redis 容器并跑集成测试 |
| `just lint` | PHPStan level 9 静态检查 |
| `just cs` / `just fix` | 代码风格检查（只读）/ 自动修复 |
| `just verify` | 发布前校验：lint + cs + composer 同步校验 + 全量测试 |
| `just bench [path]` / `just bench-compare` | 跑性能基准 / 与 baseline 对比 |
| `just docs-dev` / `just docs-build` | 本地起 VitePress / 构建文档站 |

单文件 / 单方法调试：

```bash
just test-file di/tests/ConfigurationTest.php
just test-filter testMethodName di/tests/ConfigurationTest.php
```

## 分支与提交约定

- **集成分支是 `v0.9`**（仓库默认分支）；从它切**短命分支**开发，完成后合回。
  分支名建议带主题前缀（如 `docs/…`、`fix/…`、`feat/…`，可加个人前缀）；
- 提交信息用**约定式提交**（`type(scope): 描述`），文档类可加 emoji 前缀
  （📝 docs / 🐛 fix / ✨ feat / 🔒 security），与本仓历史一致；
- **`composer.lock` 不入库**（`.gitignore` 忽略，owner 既有决策）：本地 `composer install`
  每次解析最新可用版本；依赖巡检由每周 `deps-weekly` workflow 承担（`composer update`
  + audit，失败自动开 issue）。取舍分析见
  [CI 依赖策略审查](reviews/ci-dependency-strategy-2026-12-03.md)；
- 改动各包 `composer.json` 后**必须**跑 `just composer-normalize`
  （同步工具是 `tools/bin/composer-json-fixer`，根文件以子包为源；CI 用 `--check` 校验）。

## 拆包机制

monorepo 里每个组件是独立 Composer 包（`<包>/src/` + 各自 `composer.json`），发布时按
子树历史拆分到 `kuiper-framework/<包>` 仓：

| 环节 | 工具 | 说明 |
|---|---|---|
| 拆分 | `tools/bin/split.sh`（封装 `tools/bin/splitsh-lite`） | 子树历史拆分，推 `kuiper-framework/<包>` 的目标分支 |
| 打 tag | `tools/bin/release.sh` | 要求 monorepo HEAD 已打版本 tag |
| 包清单 | 根 `composer.json` 的 path repositories | `just packages` 列出（16 包）；`tools/ci/split-repo/packages.txt` 同源 |
| 拆包仓 CI | `tools/ci/split-repo/`（模板 + apply 脚本） | 用法见该目录 `README.md` |

## 发版流程

推荐用一条命令（也可手动分步，见 `Justfile` 的 `tag` / `split` / `release`）：

```bash
just publish v0.9.5        # verify → git tag → 拆分推送 → 拆包仓打 tag
```

等价的 CI 路径：推 `v0.9` 分支自动拆分各仓分支（packagist 的 `dev-v0.9` 随之更新）；
推 `vN.N.N` tag 触发 `split-release.yml` 自动拆分 + 给各拆包仓打同名 tag
（依赖 org secret `SPLIT_TOKEN`）。

- **packagist**：拆包仓的 webhook 自动抓取，无需手动同步；
- **下游部署**：以 `winwin-jsonrpc-app` helm chart 部署的服务随 packagist 新版本升级；
- 发布前核对[版本兼容矩阵](guide/compatibility.md)与 CHANGELOG。

## 测试约定

测试有**四种形态**，环境不可用时用例自动 skip（守卫惯例），CI 不因缺环境而误报：

| 形态 | 入口 | 守卫 |
|---|---|---|
| 单元 | `composer test:unit` | 无外部依赖 |
| 集成 | `composer test:integration` | DB/Redis 用 `KUIPER_TEST_*` 环境变量探测，缺容器自动 skip；Swoole 用例由 `SwooleHelper` 守卫 |
| 协程 | `php tests/run-with-coroutine.php …` | 用例守卫 `Coroutine::isEnabled()`，普通形态一律 skip |
| 无扩展/无外部服务 | CI job `no-extensions`（`.github/workflows/test.yml`） | 不装 swoole/redis 扩展、不起任何 service；扩展依赖用 `#[RequiresPhpExtension]` / `class_exists` 守卫，服务不可达时 `markTestSkipped` |

- 本地真实 DB/Redis：`just test-integration-local`（MySQL 23306 / PG 25432 / Redis 26379）；
- 新增行为**必须带测试**：改什么行为就补什么用例；跳过的用例要写明守卫条件
  （见 `docs/TODO.md` 的 skip 治理结论）；
- **随机顺序 / 重复执行尚未启用**（`--order-by=random` 试点登记在 `docs/TODO.md` #28），
  现阶段测试间仍可能共享状态，写用例时注意不要隐式依赖执行顺序。

### 合并前检查清单

- [ ] `just verify`：lint + cs + composer 清单校验 + 全量测试（常规形态）。
- [ ] **无扩展 / 无外部服务形态必跑**（TODO #59）：CI job `no-extensions` 不装
      swoole/redis 扩展、不起 MySQL/PostgreSQL/Redis/beanstalkd service，全量
      `phpunit` 必须绿——用例全部 skip 是合法结果，但**不得出现 fatal/error**。
      涉及扩展或外部服务的包，两种形态都要证明全绿，不能只验证本机形态。
      本机模拟（本机已装扩展/服务时；PHP 版本路径按实际情况调整）：

      ```bash
      # 1) 构造不加载 swoole/redis 的 ini 扫描目录；PHP_INI_SCAN_DIR 必须显式
      #    指向临时目录，否则 Debian 仍会扫描 /etc/php/<ver>/cli/conf.d
      mkdir -p /tmp/php-no-ext/conf.d
      for f in /etc/php/8.2/cli/conf.d/*.ini; do
        case "$f" in *swoole*|*redis*|*xdebug*) ;; *) ln -sf "$f" /tmp/php-no-ext/conf.d/ ;; esac
      done
      cp /etc/php/8.2/cli/php.ini /tmp/php-no-ext/php.ini

      # 2) 外部服务指向关闭端口（走"服务不可达"的 skip 分支），跑全量
      env PHP_INI_SCAN_DIR=/tmp/php-no-ext/conf.d \
          KUIPER_TEST_MYSQL_DSN='mysql:dbname=kuiper_test;host=127.0.0.1;port=1;charset=utf8mb4' \
          KUIPER_TEST_PGSQL_DSN='pgsql:dbname=kuiper_test;host=127.0.0.1;port=1' \
          KUIPER_TEST_REDIS_HOST=127.0.0.1 KUIPER_TEST_REDIS_PORT=1 \
          TASK_BEANSTALK_TEST_DSN=127.0.0.1:1 TASK_BEANSTALK_TEST_DSN_2=127.0.0.1:2 \
          php -c /tmp/php-no-ext vendor/bin/phpunit --no-coverage
      ```

      判据：退出码 0 且 `Errors: 0`（skip 数随环境变化）。
- [ ] 依赖扩展的测试必须带守卫：`#[RequiresPhpExtension('xxx')]`（类/方法级）或
      `class_exists` 检查；外部服务连不上时 `markTestSkipped`，且 setUp 失败前
      不得留下未初始化的 typed property。

## 文档约定

- 文档单一来源是本仓 `docs/`（VitePress），与代码同仓同 PR；推 `v0.9` 后
  `Deploy Docs` workflow 发布到 kuiper-framework.github.io；
- 改动行为请同步更新 `docs/modules/<包>/` 对应页面；
- 本地预览：`just docs-dev`；构建校验：`just docs-build`；
- 类/方法级 API 参考可本地生成（`tools/bin/generate-phpdoc.sh`，产物不进 git），
  配置与状态见
  [phpDocumentor 落地说明](reviews/api-docs-phpdocumentor-2026-12-04.md)。

## AI worker 协作约定

本仓库大量使用 AI worker（Claude Code 等）并行开发，约定：

- **先读根 `CLAUDE.md`**：仓库布局与文档维护规则、包依赖分层、常用命令、
  composer.json 维护工具、代码风格（PHP 8.2+、属性使用）、组件扫描缓存等
  都以该文件为准——它同时是给 AI 与人的工程手册；
- worker 从 `v0.9` 切各自的短命分支工作，**每主题一个 commit**，不 push 需 owner 确认；
- 并行 worker 之间**不碰**彼此的目录：工作分配由 owner/orca 协调者指定
  （如某 worker 负责 docs/，另一 worker 负责 .github/workflows/）；
- 改动前先核对 `docs/TODO.md`：已登记的条目有现状与需求描述，执行后在条目上
  追加「；日期，姓名 执行」并移入「已完成」段；
- 审查报告、变更留档放 `docs/reviews/`（内部归档，不进站点构建）。

## 报告问题

- 缺陷与功能建议：GitHub issue；
- **安全漏洞不要走公开 issue**：见 [SECURITY.md](SECURITY.md)。
