# 变更索引（相对 v0.9.3 dev 快照）

本页汇总 **v0.9.4-RC1** 相对 **v0.9.3（dev 快照）** 的全部变更，按类型分类，并给出影响面速查。

- 逐条的**变更内容 / 依据 / 影响用户 / 用户要做什么**见
  [v0.9.4-RC1 预览版说明](./migration-v0.9.4.md)；
- 可勾选的收尾清单（含验证方法）见该页的
  [0.9 正式发布前的收尾清单](./migration-v0.9.4.md#checklist)；
- 版本兼容矩阵见 [版本兼容矩阵](./compatibility.md)；
- v0.8 → v0.9 的变更见 [v0.8 → v0.9 迁移说明](./migration-v0.9.md)。

::: tip 版本口径
本页标题与表格沿用初版 v0.9.4-RC1 的措辞，**条目集合已按 v0.9.4-RC3 核对**
（下游 support / job-queue / job-queue-server / ip-server 四个项目的升级
实测即以 RC3 为准）。
:::

::: tip 为什么这里不叫「破坏性变更」
**0.9 系列尚未正式发布**——v0.9.0 ~ v0.9.3 都是 dev 快照，packagist 上 16 个子包
只有 9 个提供了 v0.9.3，根包 `kuiper/kuiper` 从未发布过。因此下面这些条目
**不是相对某个已发布稳定版的破坏性变更**，而是「相对 v0.9.3 dev 快照的变更」。

对已经试用过 v0.9.x 快照的用户，它们仍然是有意义的接口收紧，
需要在 v0.9.4 正式版发布前处理完。
:::

::: warning RC 版本
v0.9.4-RC1 是 **RC（非稳定）** 版本。`0.9.4-RC1` **满足 `^0.9`**
（0.9 系列尚未正式发布，RC 与正式版同属 `^0.9` 区间），但 RC 本身是
non-stable，试用时仍需显式写版本号安装（见[安装步骤](./migration-v0.9.4.md#upgrade)）。
:::

## 按模块导航

43 条变更横跨 16 个子包。下表按模块列出条目号，点击跳转到该条目在
[v0.9.4-RC1 预览版说明](./migration-v0.9.4.md)中的详述；跨模块条目
（M19 / M22 / M42）在相关模块下分别列出。各模块无编号的 API 收紧
（`@deprecated` 标注、异常层级变更等）不设条目号，汇总见
[1.6 其它已核实的 API 收紧](./migration-v0.9.4.md#others)与
文末[按模块速查](#六、按模块速查)。

| 模块 | 条目 |
|---|---|
| `cache` | [M13](./migration-v0.9.4.md#m13)、[M20](./migration-v0.9.4.md#m20)、[M22](./migration-v0.9.4.md#m22)（predis 改可选）、[M34](./migration-v0.9.4.md#m34)、[M36](./migration-v0.9.4.md#m36)、[M37](./migration-v0.9.4.md#m37)、[额外项](./migration-v0.9.4.md#x1)（`allowed_classes`）、[M19](./migration-v0.9.4.md#m19)（对 `kuiper/di` 的约束抬升）；`SwooleTableCache` 访问器弃用（无编号） |
| `db` | [M1](./migration-v0.9.4.md#m1)、[M2](./migration-v0.9.4.md#m2)、[M3](./migration-v0.9.4.md#m3)、[M4](./migration-v0.9.4.md#m4)、[M5](./migration-v0.9.4.md#m5)、[M6](./migration-v0.9.4.md#m6)、[M7](./migration-v0.9.4.md#m7)、[M18](./migration-v0.9.4.md#m18)、[M19](./migration-v0.9.4.md#m19)（aura/sqlquery 7.x）、[M25](./migration-v0.9.4.md#m25)、[M26](./migration-v0.9.4.md#m26)、[M27](./migration-v0.9.4.md#m27)、[M28](./migration-v0.9.4.md#m28)、[M35](./migration-v0.9.4.md#m35)；`ErrorCode`/`SqlState` final、db 异常标记接口、`isRetryableError()` 弃用（无编号） |
| `di` | [M10](./migration-v0.9.4.md#m10)、[M15](./migration-v0.9.4.md#m15)、[M33](./migration-v0.9.4.md#m33)；`ComponentTrait` 废弃（无编号） |
| `web` | [M8](./migration-v0.9.4.md#m8)、[M14](./migration-v0.9.4.md#m14)、[M23](./migration-v0.9.4.md#m23)、[M38](./migration-v0.9.4.md#m38) |
| `rpc` | [M9](./migration-v0.9.4.md#m9)、[M24](./migration-v0.9.4.md#m24)、[M31](./migration-v0.9.4.md#m31)、[M39](./migration-v0.9.4.md#m39)、[M41](./migration-v0.9.4.md#m41)、[M42](./migration-v0.9.4.md#m42)（错误报文格式）、[M43](./migration-v0.9.4.md#m43)；零引用 SPI 弃用（无编号） |
| `otel` | 无编号：`Telemetry` 5 个方法弃用（见 [1.6 节](./migration-v0.9.4.md#others)） |
| `swoole` | [M11](./migration-v0.9.4.md#m11)、[M12](./migration-v0.9.4.md#m12)、[M32](./migration-v0.9.4.md#m32)、[M40](./migration-v0.9.4.md#m40) |
| `runtime` | [M19](./migration-v0.9.4.md#m19)（`symfony/dotenv` 硬依赖；`symfony/*` 整体版本下限） |
| `serializer` | [M22](./migration-v0.9.4.md#m22)（valinor 改可选）、[M30](./migration-v0.9.4.md#m30)、[M42](./migration-v0.9.4.md#m42)（`ExceptionNormalizer` 实现） |
| `logger` | 无变更 |
| `helper` | [M16](./migration-v0.9.4.md#m16)、[M17](./migration-v0.9.4.md#m17) |
| `event` | 无接口变更（仅 `symfony/event-dispatcher` 约束收紧，见 [M19](./migration-v0.9.4.md#m19)） |
| `http-client` | 无接口变更 |
| `console` | 无接口变更（仅 `symfony/console` 约束收紧，见 [M19](./migration-v0.9.4.md#m19)） |
| `resilience` | [M29](./migration-v0.9.4.md#m29)；`maxWaitDurationInHalfOpenState` 废弃（无编号） |
| `reflection` | 无编号：`ReflectionException` 基类变更（见 [1.6 节](./migration-v0.9.4.md#others)） |

> 全局条目（不归属单一模块）：[M21](./migration-v0.9.4.md#m21)——PHP 版本下限统一为 `^8.2`。

## 影响面速查

| 维度 | 结论 |
|---|---|
| 是否需要改代码 | **是**。43 条变更中，12 条会导致**致命错误 / 编译错误**（M1 ~ M3 被删类、M5 继承 final 类、M6 访问私有属性、M12 / M13 / M25 ~ M29 接口新增方法），必须修改代码；M30 / M35 两条**漏捕异常**路径会以未捕获异常形式 fatal。另有两条**反向修复**（M39 / M40）：v0.9.3 下生成即 Fatal 的代理签名在 RC1 恢复可用，无需改动 |
| 改动量最大的模块 | `db`（删 3 组类 + 接口扩展 + 属性可见性变更 + 异常层级与 SQLSTATE 翻译变更 + 依赖约束变更）、`cache`（接口扩展 + 驱动选项收紧 + `deleteItem` 语义变化 + 文件驱动目录校验）、`web`（会话 Cookie 默认值 + 安全加固 + 限流类更名） |
| 是否需要改配置 | **是**。会话 Cookie 安全属性、可信代理、可信代理跳数、Redis 白名单、RPC 服务端中间件键、**RPC 客户端的 host / port 默认值（M43）**、`OTEL_INSTRUMENTATION_DB_ENABLED` 取值、连接池 `PoolConfig` 键名与取值区间、`Ephemeral` 的 `serialized` 键均需复核 |
| 是否需要改依赖 | **是**。`symfony/*` 必须升到 `>= 6.4.51` 或 `>= 7.4.24`（该整体下限由 `symfony/serializer` 决定——5 条 CVE-2026 公告受影响止于 6.4.50 / 7.4.23；`symfony/runtime` 自身自 6.4.40 / 7.4.12 起即安全，见 [compatibility.md](./compatibility.md#已知安全公告与不可用版本)）；`predis/predis` 与 `cuyz/valinor` 需显式安装；**依赖 `.env` 的根包用户需显式安装 `symfony/dotenv`**（根包不再传递携带）；PHP 需升到 8.2+；`kuiper/cache` 要求 `kuiper/di` ≥ `0.9.4` |
| 是否需要重新生成代码 | 视使用情况：自定义 `ChannelInterface` / `StatementInterface` / `DriverInterface` / `StrategyInterface` / `ClusterInterface` / `DateTimeFactoryInterface` 实现、熔断 `StateStore` / `Counter` 实现、`#[Repository]` 子类、`ObjectConverter` 子类 |
| 运行时是否可能静默行为变化 | **是**。M9（RPC 重试）、M18（DB 埋点开关）、Redis `allowed_classes`、M34（`deleteItem` 不再级联清组）、**M19 dotenv 移除（`.env` 静默失效）** 这几类**不报错**，需主动验证 |
| 调整工作量估计 | 仅使用 `runtime` + `web` 的典型应用：约 0.5 ~ 1 人日；深度使用 `db` / `rpc` / `cache` / `resilience` 扩展点的应用：2 ~ 5 人日 |

::: danger 安全提示：`Statement::set()` 的字符串分支是 SQL 注入面
`set($column, $value)` 的**字符串** `$value` 会被**原样拼进 SQL**（不转义、不绑定，
行为与 v0.8 一致）——把用户输入传给 `set()` 即构成 SQL 注入。需要写入字符串
请用 `cols()`（始终走绑定层）；需要写值请用标量类型（v0.9 起走 kuiper 绑定层）。
详见 [v0.9.4-RC1 预览版说明的安全提示](./migration-v0.9.4.md#set-security)。
:::

## 一、删类（类 / 接口被物理删除）

被删除的类在换到 RC1 后引用即 `class not found`（致命错误）。

| 编号 | 被删对象 | 依据 | 替代方案 | 预览版说明 |
|---|---|---|---|---|
| M1 | `kuiper\db\converter\ObjectConverter` | `7dd00942` | `kuiper\db\converter\JsonObjectConverter` | [M1](./migration-v0.9.4.md#m1) |
| M2 | `kuiper\db\event\BeforePersistEvent`<br>`kuiper\db\event\AfterPersistEvent`<br>`kuiper\db\event\AbstractPersistEvent` | `3d201b5f` | 无（事件从未被派发） | [M2](./migration-v0.9.4.md#m2) |
| M3 | `kuiper\db\sharding\ConnectionFactoryInterface` | `b403ab09` | `kuiper\db\sharding\Cluster` / `ClusterInterface` | [M3](./migration-v0.9.4.md#m3) |

> 三个对象在删除前均已先被标注 `@deprecated`（提交 `faf49b86`），并在 owner 批准后物理删除。

## 二、签名与可见性变更

| 编号 | 变更 | 依据 | 失败形态 | 预览版说明 |
|---|---|---|---|---|
| M4 | `MetaModelException` 基类 `\Exception` → `\RuntimeException` | `d3767990` | 捕获层级变化（`catch (\Exception)` 仍可捕获） | [M4](./migration-v0.9.4.md#m4) |
| M5 | `#[Repository]` 属性类变 `final` | `255c67e1` | **编译错误**：不能继承 final 类 | [M5](./migration-v0.9.4.md#m5) |
| M6 | `#[Enumerated]` 的 `$value` `public readonly` → `private readonly`（新增 `@deprecated getValue()`） | `255c67e1` | **致命错误**：`Cannot access private property` | [M6](./migration-v0.9.4.md#m6) |
| M7 | 使用 `#[Enumerated]` 触发 `E_USER_DEPRECATED` | `bf2186aa` | 若把 deprecated 配成异常，元模型构建期抛错 | [M7](./migration-v0.9.4.md#m7) |
| M10 | `writeProxiesToFile(true, ...)` 在 PHP >= 8.4 抛 `InvalidArgumentException` | `141ae4a6` | 启动期抛异常 | [M10](./migration-v0.9.4.md#m10) |
| M11 | `PoolHelper::call()` → `PoolExecutor::withConnection()`（旧类标 `@deprecated`） | `02801086` | 行为一致，仅弃用 | [M11](./migration-v0.9.4.md#m11) |
| M12 | `ChannelInterface` 新增 `waitingConsumers(): int` | `41b829b4` | **致命错误**：未实现接口方法 | [M12](./migration-v0.9.4.md#m12) |
| M13 | `cache\stash\DriverInterface` 新增 `delete(string $key): bool` | `7fbd48b6` | **致命错误**：直接实现接口的驱动未实现新方法（继承 `AbstractDriver` 者有默认实现） | [M13](./migration-v0.9.4.md#m13) |
| M14 | `SlidingWindowRateLimiter` → `FixedWindowRateLimiter`（旧类保留为 `@deprecated` 子类） | `a6926049` | 行为一致，仅弃用 | [M14](./migration-v0.9.4.md#m14) |
| M15 | `di\ComponentScanner::register()` 标 `@deprecated`（无等价公开扩展点） | `1efc8846` | 行为一致，仅弃用 | [M15](./migration-v0.9.4.md#m15) |
| M16 | `helper\Arrays::toMap()` 标 `@deprecated`（改用 `assoc()`） | `3a401678` | 行为一致，仅弃用 | [M16](./migration-v0.9.4.md#m16) |
| M17 | `helper\ConfigAwareTrait::$config` 为不可空（**v0.9.0 起即已生效**，RC1 无新增） | `e2b1aedf` | 访问未初始化属性抛 `Error` | [M17](./migration-v0.9.4.md#m17) |
| M25 | `db\StatementInterface` 新增 `getStatement()` / `getBindValues()` / `getStartTime()`（v0.9.3 只在 `@method` 注解上） | `3dd22886` | **致命错误**：未实现接口方法 | [M25](./migration-v0.9.4.md#m25) |
| M26 | `db\sharding\StrategyInterface` 新增 `getFields(): array` | `5e746435` | **致命错误**：未实现接口方法 | [M26](./migration-v0.9.4.md#m26) |
| M27 | `db\sharding\ClusterInterface` 新增 `getConnectionPool(int): ConnectionPoolInterface` | `03d12780` | **致命错误**：未实现接口方法 | [M27](./migration-v0.9.4.md#m27) |
| M28 | `db\DateTimeFactoryInterface` 新增 `dateToString(\DateTimeInterface): string`（`DateConverter` 已依赖它） | `90fbd99a` | **致命错误**：自定义时间工厂未实现方法；`DateConverter` 落库日期格式随之变化 | [M28](./migration-v0.9.4.md#m28) |
| M29 | `resilience` 的 `StateStore` 新增 `getAttempts()` / `setAttempts()`，`Counter` 新增 `tryConsume()` | `527ca314`、`f2a7901e` | **致命错误**：未实现接口方法 | [M29](./migration-v0.9.4.md#m29) |
| M30 | `serializer` 的 JSON 异常统一为 `MalformedJsonException extends SerializeException extends \Exception`（原为 `\InvalidArgumentException` / `\JsonException`） | `75147a7b` | **漏捕 → fatal**：`catch (\InvalidArgumentException)` / `catch (\JsonException)` 失效 | [M30](./migration-v0.9.4.md#m30) |

另有以下 API 收紧，一并影响下游（详见[预览版说明 1.6 节](./migration-v0.9.4.md#others)）：

| 变更 | 依据 |
|---|---|
| `kuiper\db\constants\ErrorCode` / `SqlState` 声明为 `final` | `d3767990` |
| `kuiper\reflection\ReflectionException` 基类改为继承 `\RuntimeException` | `eadab2e8` |
| `kuiper\db\Connection::isRetryableError()` 弃用 | `dea46f02` |
| `kuiper\otel\Telemetry` 的 5 个投机性公共方法标 `@deprecated` | `7da6ef47` |
| `kuiper\di\ComponentTrait` 标废弃 | `30f470e7` |
| `kuiper\rpc` 的零引用 SPI 类标 `@deprecated` | `0fc95a08` |
| `kuiper\cache\SwooleTableCache` 未用访问器标 `@deprecated` | `f8c0cc81` |
| `kuiper\resilience` 的 `maxWaitDurationInHalfOpenState` 配置项标废弃 | `db5f59fe` |

## 三、默认值变更

签名不变，但**默认行为不同**——这一类不会报错，需要主动复核。

| 编号 | 配置 / 参数 | v0.9.3（dev 快照） | v0.9.4-RC1 | 依据 | 预览版说明 |
|---|---|---|---|---|---|
| M8 | `application.web.session.cookie_httponly` | 读 PHP ini（实际 `false`） | `true` | `94da13bb`、`413c45e1` | [M8](./migration-v0.9.4.md#m8) |
| M8 | `application.web.session.cookie_samesite` | 读 PHP ini（实际未设置） | `Lax` | `94da13bb` | [M8](./migration-v0.9.4.md#m8) |
| M8 | `application.web.session.cookie_secure` | 读 PHP ini（实际 `false`） | `null`（按请求是否 https 自动决定） | `94da13bb` | [M8](./migration-v0.9.4.md#m8) |
| M9 | `rpc\client\middleware\Retry::$idempotentPatterns` | `['*']`（重试所有方法） | `[]`（**不重试任何方法**） | `72fa956d` | [M9](./migration-v0.9.4.md#m9) |
| 额外 | `cache\stash\driver\RedisDriver::$allowedClasses` | `true` | `false` | `d633bdf4` | [额外项](./migration-v0.9.4.md#x1) |
| M24 | `application.rpc.server.middleware` → `middlewares` | 单数键 | 复数键优先（单数键仍兼容） | `cca97c7c`、`2767a9ca` | [M24](./migration-v0.9.4.md#m24) |
| M31 | `rpc\server\middleware\AuthenticationMiddleware` 新增 `requireExp` 参数 | 无该参数（不校验 exp） | 缺省 `true`：token 不带 `exp` 一律 401 | `d9363228` | [M31](./migration-v0.9.4.md#m31) |
| M43 | `application.rpc.default.host` | `localhost` | 未配置（客户端没写 ns 时回退 `localhost`） | `9b61b0ce` | [M43](./migration-v0.9.4.md#m43) |
| M43 | `application.rpc.default.port` | `8080` | `8000`（与 v0.8 时代 `JSONRPC_DEFAULT_PORT` 一致） | `9b61b0ce` | [M43](./migration-v0.9.4.md#m43) |

## 四、约束变更（依赖 / 运行环境）

| 编号 | 对象 | v0.9.3（dev 快照） | v0.9.4-RC1 | 依据 | 预览版说明 |
|---|---|---|---|---|---|
| M18 | `OTEL_INSTRUMENTATION_DB_ENABLED` | v0.9.0 / v0.9.1：无该开关（db 包尚无埋点） | 必须严格等于 `'true'`（**v0.9.2 起即如此**，v0.9.3 → RC1 无变化） | `ea503994` | [M18](./migration-v0.9.4.md#m18) |
| M19 | `symfony/dotenv`、`event-dispatcher`、`runtime` | `^7.3` | `^6.4 \|\| ^7.4` | `b90e802b` | [M19](./migration-v0.9.4.md#m19) |
| M19 | **根包 `kuiper/kuiper` 的 `symfony/dotenv`** | `require`（随根包传递给下游） | `require-dev`（不再由根包直接传递；但同批次 `kuiper/runtime` 已提为 **硬依赖**，用 Runtime 引导的应用 `.env` 仍默认加载） | `909a53aa` | [M19 dotenv](./migration-v0.9.4.md#m19-dotenv) |
| M19 | **`kuiper/runtime` 的 `symfony/dotenv`** | 无声明（依赖根包携带 / 应用自行安装） | **`require` 硬依赖** `^6.4 \|\| ^7.4`（兜住 `.env` 静默失效；根包 require 同步覆盖） | 当前分支 | [M19 dotenv](./migration-v0.9.4.md#m19-dotenv) |
| M19 | `symfony/console`、`serializer`、`cache`（require-dev） | `*` / `^6.0` | `^6.4 \|\| ^7.4` | `b90e802b`、`4a7bd750` | [M19](./migration-v0.9.4.md#m19) |
| M19 | `aura/sqlquery` | `^3.0` | `^3.0 \|\| ^7.0`（7.x 需 PHP ^8.4） | `f7b4f47f` | [M19](./migration-v0.9.4.md#m19) |
| M21 | PHP 版本下限 | `>=8.1` / `^8.1` | `^8.2` | 见 M21 说明 | [M21](./migration-v0.9.4.md#m21) |
| M22 | `kuiper/cache` 的 `predis/predis` | 硬依赖 | `suggest`（可选） | `e053219c` | [M22](./migration-v0.9.4.md#m22) |
| M22 | `kuiper/serializer` 的 `cuyz/valinor` | 硬依赖 | `suggest`（可选） | `17f8c4b7` | [M22](./migration-v0.9.4.md#m22) |
| M19 | `kuiper/cache` 对 `kuiper/di` 的约束 | `^0.9` | `^0.9.4@RC`（正式版 `0.9.4` 同样满足） | `c9d8d81e` | [M19](./migration-v0.9.4.md#m19) |

> 除上表列出的约束外，各子包 `composer.json` 中互相依赖的约束仍是 `^0.9`，**无需放宽**：
> 0.9 系列尚未正式发布，RC 与正式版同属 `^0.9`，`0.9.4-RC1` 天然满足现有约束
> （详见[安装步骤](./migration-v0.9.4.md#upgrade)）。
>
> 例外：`kuiper/cache` 对 `kuiper/di` 的约束已抬到 `^0.9.4@RC`——`#[Cacheable]`
> 实现了本次新增的 `PureMetadataComponentInterface`，停留在 `^0.9` 会让只升级
> `kuiper/cache` 的项目在 DI 扫描时报 `Interface not found` Fatal。

## 五、行为变更

签名不变，运行时结果与 v0.9.3 不同。

| 编号 | 变更 | 依据 | 影响 / 失败形态 | 预览版说明 |
|---|---|---|---|---|
| M20 | 新增 `cache\attribute\Cacheable`：被扫到的 `#[Cacheable]` 类自动并入 Redis `allowed_classes` 白名单 | `0cacdb67` | 新增能力，无破坏 | [M20](./migration-v0.9.4.md#m20) |
| M23 | 新增 `application.web.trusted_proxies` 配置入口（支持 CIDR），可信代理下客户端 IP 从右向左解析 | `0fc43d3d`、`94bdcb23`、`a5deeb48` | 新增能力，无破坏 | [M23](./migration-v0.9.4.md#m23) |
| M23 | 会话反序列化禁止对象实例化：含对象的键被丢弃并告警 | `991b89dc`、`098e8995` | **静默**：含对象的键被丢弃 | [M23](./migration-v0.9.4.md#m23) |
| M23 | 生产环境**强制**禁用错误堆栈显示（`include_stacktrace` 恒为 `never`） | `c529a356` | **静默**：堆栈恒为 never | [M23](./migration-v0.9.4.md#m23) |
| M32 | `swoole` 的 `PoolConfig` 构造期拒绝未知选项、非法值与 `min > max`（原静默忽略） | `281010cb`、`fec170a0` | **启动失败**：装配期抛 `InvalidArgumentException` | [M32](./migration-v0.9.4.md#m32) |
| M33 | `di` 的同接口双组件（无 `value:` 别名）由静默覆盖改抛 `InvalidAttribute` | `0c0c07d7` | 错误暴露时机从装配期推迟到**首次 `get()`**（请求期） | [M33](./migration-v0.9.4.md#m33) |
| M34 | `cache` 的 `deleteItem()` 改为精确删除：Redis 分组键不再级联失效整组 | `58b22ef9` | **静默读到脏数据**（不报错）；Ephemeral 的前缀误删被顺带修复 | [M34](./migration-v0.9.4.md#m34) |
| M35 | `db` 的 SQLSTATE → 领域异常翻译（约束冲突 → `DataIntegrityViolationException`，死锁 → `DeadlockException`） | `b4af0208` | **漏捕 → fatal**：`catch (\PDOException)` 失效 | [M35](./migration-v0.9.4.md#m35) |
| M36 | `cache` 的 `FileDriver` 校验缓存目录属主并拒绝符号链接（含 metadata 目录） | `34b369a8` | **启动失败**：混合 uid 或软链目录部署在构造期抛 `RuntimeException` | [M36](./migration-v0.9.4.md#m36) |
| M37 | `cache` 的 `Ephemeral` 不再接受 `serialized` 选项（v0.9.3 的合法首选键） | `e311e2d8`、`914dac44` | **装配期硬失败**：`Unknown Ephemeral option: "serialized"` | [M37](./migration-v0.9.4.md#m37) |
| M38 | `web` 新增 `application.web.trusted_proxy_hops`（缺省 `1`）：可信代理链剥离层数受限，宽私网网段启动告警 | `541adc87` | **默认行为不变**；多级可信代理需显式调大跳数，否则客户端 IP 取到中间代理地址 | [M38](./migration-v0.9.4.md#m38) |
| M39 | `rpc` 客户端代理生成修复：参数默认值 / variadic / 联合返回类型不再丢失（v0.9.3 生成即 Fatal），代理类名掺入接口 FQCN 摘要 | `51a6eed7`、`cd198602` | **从不可用变可用**；曾为绕开 Fatal 改过的接口签名可恢复 | [M39](./migration-v0.9.4.md#m39) |
| M40 | `swoole` 连接代理生成修复：`?static` 可空性保留、`self`/`parent` 解析为声明类名、不可代理类生成期提前校验；`GENERATOR_VERSION` 3 → 7（落盘代理自动重新生成） | `5cfbe2ce`、`365f3437`、`0bdb3b0c` | **从运行期 `TypeError` / 编译期 fatal 变为生成期明确报错**；旧代理缓存自动失效 | [M40](./migration-v0.9.4.md#m40) |
| M41 | `RPC_SERVER_CODEC=json` 无法兼容 v0.8 客户端；新增诊断：服务端收到带 `@extended` 的请求时记 warning（默认仍是 `tars`，行为不变） | 互操作验证（minikube）报告 §7 | **误配时静默失败**：客户端不报错、字段全空；告警只提示不阻断 | [M41](./migration-v0.9.4.md#m41) |
| M42 | 错误报文 `error.data` 由 `base64(php serialize)` 改为 `base64(json)`；v0.9 客户端已向后兼容 v0.8 报文 | 互操作验证报告 §6.2 / §6.3 | 跨版本混跑时 v0.8 客户端打 `unserialize` Notice（功能不中断）；**升级次序：先升服务端并保持 `tars`，再升客户端** | [M42](./migration-v0.9.4.md#m42) |
| M43 | RPC 客户端零配置寻址：未配置 host 时以服务命名空间（ns）为主机名，恢复 v0.8 寻址语义；`NamespaceAsHost` 复活为运行时兜底（`Endpoint` 新增 `withHost()` / `withPort()`） | v0.8 行为对齐 | **显式配置不受影响**；依赖旧默认 `localhost:8080` 的客户端端口变为 8000，需显式配置回 8080 | [M43](./migration-v0.9.4.md#m43) |

## 六、按模块速查

| 模块 | 涉及的变更 |
|---|---|
| `db` | M1、M2、M3、M4、M5、M6、M7、M25、M26、M27、M28、M35、M18、M19（aura）、`ErrorCode`/`SqlState` final、`Connection::isRetryableError()` 弃用、`set()` 字符串分支注入面（[安全提示](./migration-v0.9.4.md#set-security)） |
| `web` | M8、M14、M23（trusted_proxies / 会话禁对象 / 禁堆栈）、M38（trusted_proxy_hops） |
| `cache` | M13、M20、M22、M34、M36、M37、`allowed_classes` 缺省收紧、对 `kuiper/di` 的约束抬到 `^0.9.4@RC`（M19）、`SwooleTableCache` 访问器弃用 |
| `rpc` | M9、M24、M31、M39（代理签名修复）、M41（codec 误配告警）、M42（错误报文格式）、M43（零配置寻址：host/port 默认值变更 + `NamespaceAsHost` 复活）、`RpcClient` 零引用 SPI 弃用 |
| `swoole` | M11、M12、M32、M40（连接代理修复，`GENERATOR_VERSION` 3 → 7） |
| `di` | M10、M15、M33、`ComponentTrait` 弃用 |
| `helper` | M16、M17 |
| `otel` | `Telemetry` 的 5 个公共方法弃用 |
| `reflection` | `ReflectionException` 基类变更 |
| `resilience` | M29、`maxWaitDurationInHalfOpenState` 配置项弃用 |
| `serializer` | M30、M42（`ExceptionNormalizer` 兼容 v0.8 serialize 报文） |
| `console` / `event` / `http-client` | 无接口变更（仅 `symfony/console` 约束收紧） |
| `runtime` | M19 dotenv：根包不再直接传递 `symfony/dotenv`，改由 `kuiper/runtime` 硬依赖兜住（`.env` 默认加载；未用 Runtime 引导的应用仍需自行声明） |
