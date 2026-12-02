# 变更索引（相对 v0.9.3 dev 快照）

本页汇总 **v0.9.4-RC1** 相对 **v0.9.3（dev 快照）** 的全部变更，按类型分类，并给出影响面速查。

- 逐条的**变更内容 / 依据 / 影响用户 / 用户要做什么**见
  [v0.9.4-RC1 预览版说明](./migration-v0.9.4.md)；
- 可勾选的收尾清单（含验证方法）见该页的
  [0.9 正式发布前的收尾清单](./migration-v0.9.4.md#checklist)；
- 版本兼容矩阵见 [版本兼容矩阵](./compatibility.md)；
- v0.8 → v0.9 的变更见 [v0.8 → v0.9 迁移说明](./migration-v0.9.md)。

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

## 影响面速查

| 维度 | 结论 |
|---|---|
| 是否需要改代码 | **是**。24 条变更中，7 条会导致**致命错误 / 编译错误**（未实现接口方法、继承 final 类、访问私有属性、被删类），必须修改代码 |
| 改动量最大的模块 | `db`（删 3 组类 + 属性可见性变更 + 异常层级变更 + 依赖约束变更）、`web`（会话 Cookie 默认值 + 安全加固 + 限流类更名）、`cache`（接口扩展 + 依赖可选化 + 白名单默认值） |
| 是否需要改配置 | **是**。会话 Cookie 安全属性、可信代理、Redis 白名单、RPC 服务端中间件键、`OTEL_INSTRUMENTATION_DB_ENABLED` 取值均需复核 |
| 是否需要改依赖 | **是**。`symfony/*` 必须升到 `>= 6.4.51` 或 `>= 7.4.24`；`predis/predis` 与 `cuyz/valinor` 需显式安装；PHP 需升到 8.2+ |
| 是否需要重新生成代码 | 视使用情况：自定义 `ChannelInterface` 实现、自定义 `DriverInterface` 实现、`#[Repository]` 子类、`ObjectConverter` 子类 |
| 运行时是否可能静默行为变化 | **是**。M9（RPC 重试）、M18（DB 埋点开关）、Redis `allowed_classes` 三条**不报错**，需主动验证 |
| 调整工作量估计 | 仅使用 `runtime` + `web` 的典型应用：约 0.5 ~ 1 人日；深度使用 `db` / `rpc` / `cache` 扩展点的应用：2 ~ 5 人日 |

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

## 四、约束变更（依赖 / 运行环境）

| 编号 | 对象 | v0.9.3（dev 快照） | v0.9.4-RC1 | 依据 | 预览版说明 |
|---|---|---|---|---|---|
| M18 | `OTEL_INSTRUMENTATION_DB_ENABLED` | v0.9.0 / v0.9.1：无该开关（db 包尚无埋点） | 必须严格等于 `'true'`（**v0.9.2 起即如此**，v0.9.3 → RC1 无变化） | `ea503994` | [M18](./migration-v0.9.4.md#m18) |
| M19 | `symfony/dotenv`、`event-dispatcher`、`runtime` | `^7.3` | `^6.4 \|\| ^7.4` | `b90e802b` | [M19](./migration-v0.9.4.md#m19) |
| M19 | `symfony/console`、`serializer`、`cache`（require-dev） | `*` / `^6.0` | `^6.4 \|\| ^7.4` | `b90e802b`、`4a7bd750` | [M19](./migration-v0.9.4.md#m19) |
| M19 | `aura/sqlquery` | `^3.0` | `^3.0 \|\| ^7.0`（7.x 需 PHP ^8.4） | `f7b4f47f` | [M19](./migration-v0.9.4.md#m19) |
| M21 | PHP 版本下限 | `>=8.1` / `^8.1` | `^8.2` | 见 M21 说明 | [M21](./migration-v0.9.4.md#m21) |
| M22 | `kuiper/cache` 的 `predis/predis` | 硬依赖 | `suggest`（可选） | `e053219c` | [M22](./migration-v0.9.4.md#m22) |
| M22 | `kuiper/serializer` 的 `cuyz/valinor` | 硬依赖 | `suggest`（可选） | `17f8c4b7` | [M22](./migration-v0.9.4.md#m22) |

> 各子包 `composer.json` 中互相依赖的约束仍是 `^0.9`，**无需放宽**：0.9 系列尚未
> 正式发布，RC 与正式版同属 `^0.9`，`0.9.4-RC1` 天然满足现有约束
> （详见[安装步骤](./migration-v0.9.4.md#upgrade)）。

## 五、行为变更

签名不变，运行时结果与 v0.9.3 不同。

| 编号 | 变更 | 依据 | 预览版说明 |
|---|---|---|---|
| M20 | 新增 `cache\attribute\Cacheable`：被扫到的 `#[Cacheable]` 类自动并入 Redis `allowed_classes` 白名单 | `0cacdb67` | [M20](./migration-v0.9.4.md#m20) |
| M23 | 新增 `application.web.trusted_proxies` 配置入口（支持 CIDR），可信代理下客户端 IP 从右向左解析 | `0fc43d3d`、`94bdcb23`、`a5deeb48` | [M23](./migration-v0.9.4.md#m23) |
| M23 | 会话反序列化禁止对象实例化：含对象的键被丢弃并告警 | `991b89dc`、`098e8995` | [M23](./migration-v0.9.4.md#m23) |
| M23 | 生产环境**强制**禁用错误堆栈显示（`include_stacktrace` 恒为 `never`） | `c529a356` | [M23](./migration-v0.9.4.md#m23) |

## 六、按模块速查

| 模块 | 涉及的变更 |
|---|---|
| `db` | M1、M2、M3、M4、M5、M6、M7、M18、M19（aura）、`ErrorCode`/`SqlState` final、`Connection::isRetryableError()` 弃用 |
| `web` | M8、M14、M23（trusted_proxies / 会话禁对象 / 禁堆栈） |
| `cache` | M13、M20、M22、`allowed_classes` 缺省收紧、`SwooleTableCache` 访问器弃用 |
| `rpc` | M9、M24、`RpcClient` 零引用 SPI 弃用 |
| `swoole` | M11、M12 |
| `di` | M10、M15、`ComponentTrait` 弃用 |
| `helper` | M16、M17 |
| `otel` | `Telemetry` 的 5 个公共方法弃用 |
| `reflection` | `ReflectionException` 基类变更 |
| `resilience` | `maxWaitDurationInHalfOpenState` 配置项弃用 |
| `console` / `event` / `http-client` | 无接口变更（仅 `symfony/console` 约束收紧） |
