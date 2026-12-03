# 版本兼容矩阵

本页列出 **v0.9.4-RC1** 支持的 PHP 版本、Symfony 版本线、`aura/sqlquery` 版本线，
以及各主要依赖的版本区间与 CI 实测矩阵。

- 变更索引（相对 v0.9.3 dev 快照）见 [变更索引](./breaking-changes.md)；
- 安装步骤见 [v0.9.4-RC1 预览版说明](./migration-v0.9.4.md#upgrade)。

::: warning 与当前代码的差异
本文档按**发布目标**撰写。各子包 `composer.json` 目前的 `php` 约束仍是 `^8.1`
（根包 `>=8.1`），发布前需统一收紧为 `^8.2`（理由见 M21）——**以发版时的实际
`composer.json` 为准**。
:::

## 一、PHP

| 项 | 值 |
|---|---|
| 支持区间 | `^8.2`（即 `>=8.2 <9.0`） |
| 推荐 | 8.2 LTS 及以上的 8.x（CI 覆盖 8.2 与 8.6） |
| 最低依据 | `kuiper/otel` → `open-telemetry/sdk ^1.18` 要求 `php: ^8.2` |
| 不可用 | **8.0 / 8.1**。8.1 已于 2025-12 结束安全支持；`open-telemetry/sdk` 也不满足 |

各子包的 `php` 约束在发版时统一为 `^8.2`；根包为 `>=8.2`。

> PHP 8.4+ 另有一条行为差异：`di` 的 `ContainerBuilder::writeProxiesToFile(true, ...)`
> 在 PHP 8.4+ 直接抛 `InvalidArgumentException`（见
> [M10](./migration-v0.9.4.md#m10)）——代理类改用 PHP-DI 原生惰性加载。

## 二、Symfony

| 版本线 | 支持区间 | 最低安全版本 | 状态 |
|---|---|---|---|
| 6.4（LTS） | `^6.4` | **>= 6.4.51** | 支持，CI 覆盖 |
| 7.4 | `^7.4` | **>= 7.4.24** | 支持，CI 覆盖（安全支持至 2029-11） |
| 7.0 | — | — | **不可用**：已 EOL，无安全补丁 |
| 7.1 | — | — | **不可用**：已 EOL，无安全补丁 |
| 7.2 | — | — | **不可用**：已 EOL，无安全补丁 |
| 7.3 | — | — | **不可用**：已 EOL，无安全补丁 |
| 8.x | — | — | **未验证**：kuiper 代码按 6.4 ~ 7.4 语义适配 |

> 两条线的「最低安全版本」均由 `symfony/serializer` 决定（依据见
> [安全公告表](#已知安全公告与不可用版本)）：`symfony/runtime` 自身的修复版本为
> **6.4.40 / 7.4.12**（`CVE-2024-50340` 及其补丁绕过 `CVE-2026-47767` /
> `CVE-2026-46626` 的安全下限），低于 serializer 的下限；kuiper 整体下限取两者较高——
> 6.4 线 **6.4.51**、7.4 线 **7.4.24**。

涉及的 Symfony 组件与约束：

| 组件 | 约束 | 所在 |
|---|---|---|
| `symfony/runtime` | `^6.4 \|\| ^7.4` | `require` |
| `symfony/dotenv` | `^6.4 \|\| ^7.4` | `require`（**`kuiper/runtime` 硬依赖**，`.env` 默认加载；根包 require 同步覆盖。混版说明见 [M19 dotenv](./migration-v0.9.4.md#m19-dotenv)） |
| `symfony/event-dispatcher` | `^6.4 \|\| ^7.4` | `require` |
| `symfony/console` | `^6.4 \|\| ^7.4` | `require`（`kuiper/console` 子包）、`require-dev`（根包） |
| `symfony/serializer` | `^6.4 \|\| ^7.4` | `require-dev`（根包） |
| `symfony/cache` | `^6.4 \|\| ^7.4` | `require-dev`（根包） |

### 已知安全公告与不可用版本

| 组件 | 公告 | 受影响版本 | 修复版本 |
|---|---|---|---|
| `symfony/runtime` | `CVE-2024-50340`（补丁绕过 `CVE-2026-46626` / `CVE-2026-47767`：Web 请求可改写 `APP_ENV` / `APP_DEBUG` / `APP_PROJECT_DIR`） | `6.4.x < 6.4.40`、`7.4.x < 7.4.12` | **6.4.40 / 7.4.12** |
| `symfony/serializer` | `CVE-2026-133761`、`CVE-2026-133752`、`CVE-2026-121623`、`CVE-2026-122053`、`CVE-2026-118515` | 7.1.x 全线；6.4 线 `< 6.4.51`；7.4 线 `< 7.4.24`（受影响止于 6.4.50 / 7.4.23；5.4 线部分公告止于 5.4.56 / 5.4.57） | **6.4.51 / 7.4.24** |

> 版本事实与依据（packagist / 安全公告区间）：
>
> - `symfony/runtime`：`CVE-2024-50340` 原始公告受影响至 6.4.x `< 6.4.14`、7.1.x
>   `< 7.1.7`；补丁绕过 `CVE-2026-47767` / `CVE-2026-46626` 使 6.4 线
>   `>= 6.4.14, < 6.4.40`、7.4 线 `>= 7.1.7, < 7.4.12` 重新受影响 → 合并区间即
>   `6.4.x < 6.4.40`、`7.4.x < 7.4.12`，**runtime 自身安全下限 6.4.40 / 7.4.12**。
>   packagist 6.4 线最高 **v6.4.41**（**6.4.51 在该包不存在**，系旧文档串号）、7.4 线最高 v7.4.24。
> - `symfony/serializer`：上述 5 条公告受影响止于 **6.4.50 / 7.4.23** → 安全下限
>   **6.4.51 / 7.4.24**。packagist 实际可得：6.4 线最高 v6.4.52、7.4 线最高 v7.4.25。
> - 结论：**kuiper 整体下限由 serializer 决定（`>= 6.4.51` / `>= 7.4.24`）**；
>   runtime 行不可写 6.4.51——该版本在 runtime 包中不存在。

::: tip 为什么直接砍掉 7.1 / 7.2 / 7.3
原约束 `^6.4 || ^7.0` 允许 composer 解析到 **已 EOL 且无补丁**的 7.1 / 7.2 / 7.3，
下游会装到带漏洞的版本；`roave/security-advisories`（根包的 `require-dev`）也会直接
阻断安装。收紧到 `^6.4 || ^7.4` 后，安装即代表拿到有补丁的版本。
:::

::: warning Symfony 7.4 之前的两个语义差异
kuiper 在 kuiper 侧补齐了 7.4 之前缺失的语义，因此 **6.4 / 7.4 行为一致**：

- `InvokableCommand`（只实现 `__invoke()` 的命令支持）自 Symfony 7.3 起才有——
  kuiper 的 `ConsoleApplicationConfiguration::supportInvokableCommand()` 在 ≤ 7.2 上补齐；
- `project_dir_var` 选项处理自 Symfony 7.4 起才有——
  `kuiper\runtime\Runtime` 在父类构造之前补齐（≤ 7.3 会被完全忽略）。

审计记录：Symfony 6.4.41（当时 packagist 可得的最高 6.4 版本——旧稿此处串号写作
6.4.51，该版本在 `symfony/runtime` 的 6.4 线不存在，见上方「版本事实与依据」）与
7.1.10 / 7.1.7 双版本下 `console/tests` +
`runtime/tests` 与全量套件均 0 失败；7.4.24（原生 invokable 路径）下亦全绿。
:::

## 三、aura/sqlquery

| 版本线 | 支持区间 | PHP 要求 | 说明 |
|---|---|---|---|
| 3.x | `^3.0` | `>= 8.1` | 旧线，PHP 8.2 环境的默认解析结果 |
| 7.x | `^7.0` | **`^8.4`** | 新线，PHP 8.4+ 环境的默认解析结果 |

composer 会**随 PHP 版本隐式选择** aura 版本（`^3.0 || ^7.0`）：

| PHP | 解析到的 aura |
|---|---|
| 8.2 | 3.x |
| 8.4 / 8.5 / 8.6 | 7.x |

### aura 7.x 的行为差异

| 差异 | 说明 |
|---|---|
| 占位符改写 | `?` 被改写为 `:__N__` 形式的命名占位符 |
| `Sqlite\Select` 不再支持 `forUpdate()` | 使用 SQLite + `forUpdate()` 的代码需要改写 |

> 放宽到 `^3.0 || ^7.0` 的动机是**解除 PHP 8.6 列的安装限制**：
> aura/sqlquery 7.0.0 起要求 `php ^8.4`，之前 3.x 的约束让 PHP 8.6 环境无法解析依赖。

## 四、主要依赖版本区间

下表取自各子包 `composer.json` 的 `require`（`kuiper/*` 为子包间依赖，
声明为 `^0.9`；0.9 系列尚未正式发布，RC 与正式版同属 `^0.9`，
`0.9.4-RC1` 天然满足，**无需**放宽为 `^0.9 \|\| ^0.10`）。

| 依赖 | 约束 | 用途 |
|---|---|---|
| `aura/sqlquery` | `^3.0 \|\| ^7.0` | db 的 SQL 构造 |
| `laminas/laminas-code` | `^4.16` | rpc / web 的反射与代码生成 |
| `monolog/monolog` | `^3.0` | logger |
| `nikic/php-parser` | `^5.3.0` | reflection 的 AST 解析 |
| `php-di/php-di` | `^7.1` | di 容器 |
| `phpdocumentor/reflection-docblock` | `^5.6` | reflection 的 docblock 解析 |
| `phpstan/phpdoc-parser` | `^2.0` | reflection 的类型解析 |
| `webmozart/assert` | `^1.12 \|\| ^2.0`（db / otel）；`^1.0`（根包） | 断言 |
| `nesbot/carbon` | `^3.0`（db） | 日期时间处理 |
| `nyholm/psr7` / `nyholm/psr7-server` | `^1.0`（`psr7`，web / runtime 自带）；`^1.1`（`psr7-server`） | PSR-17 实现 / PSR-7 Server |
| `slim/slim` | `^4.0`（web） | web 路由与中间件 |
| `open-telemetry/sdk` | `^1.18`（otel） | OTel 埋点（要求 PHP `^8.2`） |
| `open-telemetry/exporter-otlp` | `^1.6`（otel） | OTLP 导出 |
| `open-telemetry/sem-conv` | `^1.45`（otel） | OTel 语义约定 |
| `psr/cache` / `psr/simple-cache` | `^3.0` | 缓存 |
| `psr/container` | `^2.0` | 容器 |
| `psr/log` | `^3.0` | 日志 |
| `psr/http-message` | `^2.0` | HTTP 消息 |
| `psr/event-dispatcher` | `^1.0` | 事件 |
| `psr/http-factory` | `^1.0` | PSR-17 工厂 |
| `psr/http-server-handler` / `psr/http-server-middleware` | `^1.0` | web 处理链 |
| `predis/predis` | `^2.2`（**可选**，见 M22） | Redis 纯 PHP 客户端 |
| `cuyz/valinor` | `^2.3`（**可选**，见 M22） | serializer 的 valinor 模式 |

### 可选依赖（`suggest`）

| 依赖 | 何时需要 |
|---|---|
| `ext-redis` | cache 的 `redis` Bean（L3 驱动）需要；纯 PHP 的 predis 走 `RedisFactory::createConnection` |
| `ext-swoole` | `SERVER_MODE=swoole` 与协程连接池需要 |
| `guzzlehttp/guzzle` | HTTP 客户端与 RPC 客户端的传输层 |
| `slim/psr7` / `laminas/laminas-diactoros` | 换用其它 PSR-17 实现（默认已自带 `nyholm/psr7`，用 `WEB_HTTP_FACTORY` 切换） |
| `twig/twig` | web 的 Twig 视图（默认用 PHP 模板不需要） |
| `symfony/serializer` | db 的 `JsonObjectConverter` 需要 |
| `cuyz/valinor` | `SERIALIZER_TYPE=valinor` 时需要 |

### 开发期依赖

| 依赖 | 约束 |
|---|---|
| `phpunit/phpunit` | `^11.0` |
| `phpstan/phpstan` | `^2.1`（+ `phpstan-phpunit ^2.0`、`extension-installer ^1.0`） |
| `mockery/mockery` | `^1.6`（已从 Prophecy 迁移，`bbf320bf`） |
| `guzzlehttp/guzzle` / `guzzlehttp/psr7` | `*` / `^2.8` |
| `twig/twig` | `^3.21` |
| `roave/security-advisories` | `dev-latest`（阻断带漏洞版本的安装） |

## 五、CI 实测矩阵

CI 配置见 `.github/workflows/test.yml`，矩阵为 **PHP 8.2 / 8.6 × Symfony 6.4 / 7.4**：

| PHP | Symfony | 状态 | 覆盖内容 |
|---|---|---|---|
| 8.2 | 6.4.* | ✅ CI 必过 | 单元测试 + 集成测试（MySQL 8.0 / PostgreSQL 17 / Redis 7 service） |
| 8.2 | 7.4.* | ✅ CI 必过 | 同上 |
| 8.6 | 6.4.* | ✅ CI 必过 | 同上（PHP 8.6 隐式解析到 aura 7.x） |
| 8.6 | 7.4.* | ✅ CI 必过 | 同上 |

矩阵说明：

- **PHP 列只有 8.2 与 8.6**——8.2 是最低支持版本，8.6 覆盖 aura 7.x 这条依赖线；
  中间版本（8.3 / 8.4 / 8.5）由两端覆盖语义，未单独成列；
- **Symfony 列只有 6.4 与 7.4**——6.4 是 LTS，7.4 是当前维护线；7.1 / 7.2 / 7.3 已 EOL
  （见第二节）；
- CI 用 `composer update --with="symfony/<组件>:<矩阵版本>"` 把
  `console` / `runtime` / `event-dispatcher` / `dotenv` / `serializer` / `cache`
  六个组件钉到同一版本线，避免混版；
- Swoole 相关的协程测试在无扩展时自动跳过（`SwooleHelper` 守卫），CI 不安装
  `ext-swoole`；
- `aura/sqlquery` 的版本随 PHP 约束隐式选择（8.2 → 3.x，8.4+ → 7.x），两条兼容线
  各由一列覆盖。

### 本地开发环境的已锁定版本

以下为本仓库 `composer.lock` 当前锁定的版本（PHP 8.2.35 环境），
可作为复现基准：

| 依赖 | 锁定版本 |
|---|---|
| `symfony/runtime` | v7.4.24 |
| `symfony/console` | v7.4.24 |
| `symfony/serializer` | v7.4.25 |
| `symfony/cache` | v7.4.25 |
| `symfony/dotenv` | v7.4.18 |
| `symfony/event-dispatcher` | v7.4.17 |
| `aura/sqlquery` | 3.0.0（PHP 8.2 → 3.x 线） |
| `nikic/php-parser` | v5.10.0 |
| `php-di/php-di` | 7.1.1 |
| `monolog/monolog` | 3.13.0 |
| `laminas/laminas-code` | 4.19.0 |
| `phpstan/phpdoc-parser` | 2.6.0 |
| `phpdocumentor/reflection-docblock` | 5.6.7 |
| `webmozart/assert` | 1.12.1 |
| `predis/predis` | v2.4.1 |
| `slim/slim` | 4.16.0 |
| `open-telemetry/sdk` | 1.18.0 |
| `open-telemetry/api` | 1.13.0 |
| `open-telemetry/exporter-otlp` | 1.6.0 |
| `open-telemetry/sem-conv` | 1.45.1 |
| `cuyz/valinor` | 2.8.0 |
| `nesbot/carbon` | 3.15.1 |
| `phpunit/phpunit` | 11.5.58 |
| `phpstan/phpstan` | 2.3.7 |

## 六、扩展要求

| 扩展 | 要求 | 用途 |
|---|---|---|
| `ext-json` | 必需 | 配置与序列化 |
| `ext-pcntl` | 必需 | 进程控制（Swoole 多进程模式） |
| `ext-pdo` | 必需 | 数据库抽象层 |
| `ext-posix` | 必需 | 进程管理 |
| `ext-redis` | 可选 | cache 的 `redis` Bean（L3 驱动） |
| `ext-swoole` | 可选 | `SERVER_MODE=swoole` 与协程连接池 |
| `ext-pdo_mysql` / `ext-pdo_pgsql` / `ext-pdo_sqlite` | 按需 | 对应数据库驱动（CI 装 mysql / pgsql / sqlite） |

## 七、kuiper 子包的传递可达性（按需声明模块）

装某个子包时，哪些模块经传递依赖自动到位、哪些必须显式 `composer require`
——下表按 0.9.4-RC3 各子包 `composer.json` 逐包核对：

| 已 require | 传递可达的 kuiper 模块 | **必须显式 require** |
|---|---|---|
| `kuiper/di` | `helper`、`reflection` | `db`、`otel`、`resilience`、`console`、`web`、`rpc`、`cache`、`event`、`logger`、`runtime`、`serializer`、`swoole` |
| `kuiper/di` + `kuiper/http-client` | `helper`、`reflection`、`rpc`、`serializer`、`swoole`、`event`、`runtime`、`web`、`logger`、`cache` | `db`、`otel`、`resilience`、`console` |
| `kuiper/kuiper`（根聚合包） | 全部 16 个子包（经 `replace`） | —（第三方依赖按 16 包 require 并集携带；`predis/predis`、`cuyz/valinor`、`twig/twig` 等 suggest 项除外。`symfony/dotenv` 经 `kuiper/runtime` 硬依赖传递、`.env` 默认加载，见 [M19 dotenv](./migration-v0.9.4.md#m19-dotenv)） |

::: warning 「传递必然齐全」的旧表述已修正
早期文档曾有「kuiper 模块经 `kuiper/di` 传递必然齐全 / 依赖图闭环」的说法，
**经实测不成立**（0.9.3 与 0.9.4-RC3 均如此）：纯 `di` / `di + http-client`
的依赖树里，`db` / `otel` / `resilience` / `console` **不可达**（下游库实测
vendor 固定 12 个 kuiper 包）。该论断只在「下游自己 require 了这些模块」的
树上成立。

判断自己需要显式 require 哪些模块：

```bash
# 代码里用到哪些 kuiper 命名空间
grep -rn 'use kuiper\\' src/

# 某个模块是否已在传递树里（无输出 = 必须显式 require）
composer why kuiper/db
```

缺声明的后果是**静默**的：模块的配置类 / bean 不注册（没有安装期报错），
代码运行到注入点才以 `Entry not found` 失败，phpstan 则报 unknown class。
典型误伤：库项目代码引用 `kuiper\db\...` 的类（如自定义 converter 依赖
`AttributeConverterRegistry`），但 composer.json 只 require 了 `kuiper/di`
——db 不在传递树里，相关 bean 不注册，跑起来才炸。
:::

## 八、静态分析（PHPStan）与可选模块

0.9 推荐的可选模块守卫模式（`#[ConditionalOnClass]`、`$container->has()`）
意味着代码会引用**未安装模块的类**，phpstan 对这些引用报 unknown class
（下游库实测：未装 `kuiper/db` 时 8 条存量报错）。两种配套做法：

- **CI 里装齐**（推荐）：库的 CI 用 require-dev 或 `composer require --dev`
  把用到的可选 kuiper 模块装上（对库项目 `composer.lock` 不入库时天然如此），
  phpstan 自然 0 报错，无需忽略规则；
- **最小安装环境下按类名收窄 ignoreErrors**（不要用宽泛的 `#.* not found#`
  放行一切）：

```neon
parameters:
    ignoreErrors:
        - '#^Class kuiper\\db\\AttributeConverterRegistry not found#'
```

两法取一即可；把「phpstan 绿」建立在宽泛忽略规则上，会掩盖真实缺声明的
模块（上一节的静默失效面）。
