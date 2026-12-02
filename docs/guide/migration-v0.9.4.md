# v0.9.4-RC1 预览版说明（相对 v0.9.3 dev 快照）

本文列出 **v0.9.4-RC1** 相对 **v0.9.3（dev 快照）** 的增量变更：删除的类、签名与可见性变更、
默认值变更、依赖与环境变量约束变更、行为变更，以及对应的调整动作。

- **接口 / 可见性变更**：类被删除、接口签名或可见性变化、默认值变化，调用方 / 实现方需要同步修改。
- **行为变更**：签名不变，但运行结果与默认行为不同。

::: tip 这不是一次「升级」，而是一次 RC 预览
**v0.9 系列尚未正式发布**：v0.9.0 ~ v0.9.3 都是开发期快照（dev snapshot），
packagist 上 16 个子包只有 9 个提供了 v0.9.3，根包 `kuiper/kuiper` 从未发布过。
因此本页列出的条目**不是相对某个已发布稳定版的破坏性变更**，
而是「相对 v0.9.3 dev 快照的变更」——只对已经试用过 v0.9.x 快照的用户有实际影响。

本页同时充当 **0.9 正式发布前的收尾清单**：照着第四节逐项处理完，
即可进入 v0.9.4 正式版的发布流程。
:::

> v0.8 → v0.9 的变更见 [v0.8 → v0.9 迁移说明](./migration-v0.9.md)。
> 本次的变更总索引见 [变更索引（相对 v0.9.3 dev 快照）](./breaking-changes.md)，
> 版本兼容矩阵见 [版本兼容矩阵](./compatibility.md)。

## 零、版本号与安装形态

### 为什么是 v0.9.4-RC1 而不是 v0.10.0-RC1

**0.9 这套版本还没正式上线**：v0.9.0 ~ v0.9.3 是 dev 快照，根包 `kuiper/kuiper`
在 packagist 上从未发布过，16 个子包中也只有 9 个能装到 v0.9.3。既然没有
「已发布稳定版被破坏」的存量用户，就没有必要为这批变更抬高主版本号。

v0.9.3 之后的 427 个提交里包含多处接口收紧（删除公开类、收紧依赖约束、
改变默认值语义），不适合用正式版号直接发布——先发 RC 让下游显式验证更稳妥。
因此本轮版本号为 **v0.9.4-RC1**，正式版仍将是 `0.9.4`（落在 `^0.9` 区间内）。

### RC 与正式版同属 `^0.9`

`^0.9` 的语义是 `>=0.9.0 <0.10.0`，**`0.9.4-RC1` 落在该区间内**。因此：

- 下游项目里现有的 `"kuiper/web": "^0.9"` 在放开稳定性约束后即可解析到 RC1，
  不需要改版本约束；
- 各子包之间互相依赖声明的 `^0.9` 同样满足 RC1，**无需放宽成 `^0.9 || ^0.10`**；
- 但 RC1 是 non-stable 版本，`composer update` 在 `prefer-stable: true` 下不会自动选中它，
  试用时仍需**显式写完整版本号**并允许 `RC` / `dev` 稳定性（见[第三节 安装步骤](#upgrade)）。

::: warning RC1 不适合直接上生产
RC 版没有稳定性承诺，`composer update` 在 `prefer-stable: true` 下也不会自动选择它。
请在预发环境完成[第四节 收尾清单](#checklist)的全部验证项后再决定是否上生产。
:::

---

## 一、相对 v0.9.3 dev 快照的变更 {#breaking}

### 1.1 删除的类与接口 {#removed}

#### M1 `kuiper\db\converter\ObjectConverter` 已删除 {#m1}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `7dd00942`（owner 2026-12-01 批准删除） |
| 变更 | `db/src/converter/ObjectConverter.php` 被物理删除；`db/composer.json` 的 `suggest` 描述同步改为指向 `JsonObjectConverter` |
| 原因 | 该类与 `JsonObjectConverter` 职责几乎重复（对象 ↔ JSON 列转换），全仓零注册零调用，且缺少 `is_string` 守卫；上一提交 `faf49b86` 已先标 `@deprecated` |

**影响用户**：在自定义 converter 中 `extends ObjectConverter`、或在实体属性上写
`#[Convert(ObjectConverter::class)]` 的项目。

**用户要做什么**：

- 继承自 `ObjectConverter` 的自定义转换器：改为继承 `JsonObjectConverter`
  （构造函数需要 `kuiper\serializer\JsonSerializerInterface`），或直接实现
  `kuiper\db\converter\AttributeConverterInterface`；
- `#[Convert(ObjectConverter::class)]` 改为 `#[Convert(JsonObjectConverter::class)]`
  **并确认该转换器已在 `AttributeConverterRegistry` 中注册**——`JsonObjectConverter`
  不在内置默认集合里（内置默认集合见 `AttributeConverterRegistry::createDefault()`），
  未注册时 `MetaModelFactory` 会抛
  `MetaModelException: Converter ... is not registered`。

#### M2 `kuiper\db\event\{BeforePersistEvent, AfterPersistEvent, AbstractPersistEvent}` 已删除 {#m2}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `3d201b5f`（owner 2026-12-01 批准删除） |
| 变更 | 三个事件类被物理删除；`db/tests` 中唯一引用它们的 `DbEventTest` 对应用例一并移除 |
| 原因 | 这三个类是半成品死代码：全仓（含 tests）**没有任何派发点**（`AbstractCrudRepository` 从不 dispatch），事件永远不会触发，监听器永远收不到 |

**影响用户**：注册了上述三个事件监听器的项目（监听器自 v0.9 起就收不到事件，
升级前后行为一致，只是类没了）。

**用户要做什么**：删除对应的监听器注册与 `use` 语句。若确实需要「持久化前后」钩子，
目前没有等价事件——请提 issue 说明场景。

#### M3 `kuiper\db\sharding\ConnectionFactoryInterface` 已删除 {#m3}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `b403ab09`（owner 2026-12-01 批准删除） |
| 变更 | `db/src/sharding/ConnectionFactoryInterface.php` 被物理删除 |
| 原因 | 全仓零实现零消费者，也不在 `DbConfiguration` 装配链路上——是暴露给使用者却无契约无接线点的公共 API；上一提交 `faf49b86` 已先标 `@deprecated` |

**影响用户**：自行实现该接口来自建分片连接的用户。

**用户要做什么**：改用 `kuiper\db\sharding\Cluster` / `ClusterInterface`
（连接池为 `ClusterConnectionPool`）。若确实需要连接工厂扩展点，请提 issue 说明场景。

### 1.2 签名与可见性变更 {#signature}

#### M4 `MetaModelException` 基类由 `\Exception` 改为 `\RuntimeException` {#m4}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `d3767990` |
| 变更 | `class MetaModelException extends \RuntimeException implements Exception`（原为 `extends \Exception`）；同提交把 `kuiper\db\constants\ErrorCode` 与 `SqlState` 声明为 `final` |
| 原因 | 原先 `catch (\RuntimeException)` 捕不到元模型错误，与框架内其它运行时异常的处理方式不一致 |

**影响用户**：捕获元模型异常的全部项目。异常层级图变化如下：

```
变更前                              变更后
\Exception                          \Exception
  └─ MetaModelException               └─ \RuntimeException
                                        └─ MetaModelException
```

- `catch (\Exception $e)` **仍然可以捕获**（`\RuntimeException` 是 `\Exception` 的子类）；
- `catch (\RuntimeException $e)` 变更前**捕不到**、变更后可以捕获；
- `catch (\LogicException $e)` / `catch (\InvalidArgumentException $e)` 变更前后都捕不到；
- 同一提交把 `ErrorCode` / `SqlState` 声明为 `final`，继承这两个常量类的代码会编译错误。

**用户要做什么**：复核异常捕获层级；继承 `ErrorCode` / `SqlState` 的类改为组合或直接引用常量。

#### M5 `#[Repository]` 属性类变为 `final` {#m5}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `255c67e1` |
| 变更 | `class Repository extends Service` → `final class Repository extends Service implements Attribute` |

**影响用户**：继承 `kuiper\db\attribute\Repository` 的自定义属性类。

**用户要做什么**：删除继承（改为组合或直接使用 `#[Repository]`）；编译期会直接报
`Class ... cannot extend final class`。

#### M6 `#[Enumerated]` 的 `$value` 由 `public readonly` 改为 `private readonly` {#m6}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `255c67e1` |
| 变更 | `public function __construct(public readonly string $value = self::ORDINAL)` → `public function __construct(private readonly string $value = self::ORDINAL)`，同时新增 `getValue(): string`（标注 `@deprecated`） |

**影响用户**：读取 `$attribute->value` 的代码（例如反射读取实体属性上的标注、
或自研工具链读取 `ORDINAL` / `STRING` 约定）。

**用户要做什么**：改用 `getValue()`。直接访问 `$attr->value` 会抛
`Error: Cannot access private property kuiper\db\attribute\Enumerated::$value`（致命错误，不可捕获）。

> `#[Enumerated]` 本身自 v0.9 起就不再被框架读取（见 M7），因此**新代码不应再使用该属性**；
> 枚举转换由 `kuiper\db\converter\PhpEnumConverter` 依据 `\UnitEnum` 自动识别。

#### M7 使用 `#[Enumerated]` 会触发 `E_USER_DEPRECATED` {#m7}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `bf2186aa` |
| 变更 | `MetaModelFactory::createProperty()` 检测到属性上的 `#[Enumerated]` 时触发 `E_USER_DEPRECATED`（`@trigger_error`，见 `db/src/metadata/MetaModelFactory.php:162`） |

**影响用户**：实体上仍保留 `#[Enumerated]` 的项目。

**用户要做什么**：删除实体属性上的 `#[Enumerated]`。若项目把 `E_USER_DEPRECATED`
配置为异常（部分框架默认如此），升级后会在**元模型构建期**直接抛错。
提交说明已注明：下个大版本该提示会升级为 `MetaModelException` 抛出。

#### M10 `di` 的 `writeProxiesToFile()` 在 PHP >= 8.4 直接抛异常 {#m10}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `141ae4a6`；实现见 `di/src/ContainerBuilder.php:157` |
| 变更 | `writeProxiesToFile(true, $dir)` 在 `PHP_VERSION_ID >= 80400` 时抛 `InvalidArgumentException`：`writeProxiesToFile() is not supported on PHP >= 8.4: proxies use native lazy loading and are never written to disk` |

**影响用户**：在 PHP 8.4+ 上开启「代理类写盘」的项目（典型是生产环境预热 / AOT 优化）。

**用户要做什么**：PHP 8.4+ 上去掉 `writeProxiesToFile(true, ...)` 调用；
代理类改用 PHP-DI 的原生惰性加载。

#### M11 `swoole` 的 `PoolHelper::call()` 迁移到 `PoolExecutor::withConnection()` {#m11}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `02801086` |
| 变更 | 新增 `kuiper\swoole\pool\PoolExecutor::withConnection()`；`PoolHelper::call()` 保留但 `PoolHelper` 类与 `call()` 方法**双双标注 `@deprecated`**（注明「将在下个大版本移除」） |

**影响用户**：直接调用 `PoolHelper::call($pool, $call)` 的代码。

**用户要做什么**：`use kuiper\swoole\pool\PoolExecutor;` 并改写为
`PoolExecutor::withConnection($pool, $call)`。两者行为完全一致（`PoolHelper::call()`
内部就是转发到 `PoolExecutor::withConnection()`）。框架内部生成的连接代理
（`ConnectionProxyGenerator`）已全部切换到新写法，无需用户干预。

#### M12 `swoole` 的 `ChannelInterface` 新增 `waitingConsumers(): int` {#m12}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `41b829b4`；接口见 `swoole/src/coroutine/ChannelInterface.php` |
| 变更 | 接口新增方法 `waitingConsumers(): int`，语义为「正在等待从通道取数据的消费者数量」（连接池场景下即「正在等待可用连接」的协程数）；不支持阻塞等待的实现（如 `SplQueueChannel`）返回 0 |

**影响用户**：自行实现 `kuiper\swoole\coroutine\ChannelInterface` 的项目。

**用户要做什么**：在自定义实现里补上 `waitingConsumers(): int`。
**未实现新方法的类在 PHP 8.1+ 会直接致命错误**（`Class ... contains 1 abstract method and must therefore be declared abstract or implement the remaining methods`）。

#### M13 `cache` 的 `DriverInterface` 新增 `delete(string $key): bool` {#m13}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `7fbd48b6`；接口见 `cache/src/stash/DriverInterface.php` |
| 变更 | 接口新增 `delete(string $key): bool`（精确删除单个键，不做键树 / 前缀级联），供 PSR-6 的 `CacheItemPool::deleteItem()` 使用 |

**影响用户**：**直接实现 `DriverInterface`（而非继承 `AbstractDriver`）的第三方驱动**。

**用户要做什么**：

- 继承 `kuiper\cache\stash\driver\AbstractDriver` 的驱动**无需改动**——基类已提供默认实现
  （转调 `clear($key)`），见 `cache/src/stash/driver/AbstractDriver.php:63`；
- 直接实现接口的驱动必须自行实现 `delete()`，否则**致命错误**（接口方法未实现）。

#### M14 `web` 的 `SlidingWindowRateLimiter` 更名为 `FixedWindowRateLimiter` {#m14}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `a6926049` |
| 变更 | 新增 `kuiper\web\ratelimit\FixedWindowRateLimiter`（真正实现的是固定窗口）；旧类 `SlidingWindowRateLimiter` 保留为**空子类**并标注 `@deprecated`（注明「实现的是固定窗口而非滑动窗口……未来版本移除」） |

**影响用户**：直接 `new SlidingWindowRateLimiter(...)` 或在配置里按类名引用它的项目。

**用户要做什么**：改用 `FixedWindowRateLimiter`。行为完全一致（旧类只是继承新类）。

#### M15 `di` 的 `ComponentScanner::register()` 标注 `@deprecated` {#m15}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `1efc8846`；实现见 `di/src/ComponentScanner.php:56` |
| 变更 | `ComponentScanner::register(string $componentClass): void` 标注 `@deprecated`，docblock 明确「维护一个进程级可变的静态全局数组，且仓库内外均无调用方；扫描注解集合应保持不可变。**当前没有等价的公开扩展点**」 |

**影响用户**：调用该静态方法往全局组件集合里塞类的项目。

**用户要做什么**：改为在 `component_scan` 配置里声明扫描命名空间，或使用
`#[Component]` 标注。若确有扩展需求，请提 issue 增加构造参数。

#### M16 `helper` 的 `Arrays::toMap()` 标注 `@deprecated` {#m16}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `3a401678`；实现见 `helper/src/Arrays.php:164` |
| 变更 | `Arrays::toMap()` 标注 `@deprecated`，docblock 指向替代方案 `Arrays::assoc()`（`helper/src/Arrays.php:120`）；同提交把 `Arrays::merge()` 的参数声明改为数组类型 |

**影响用户**：调用 `Arrays::toMap()` 的项目；以及向 `Arrays::merge()` 传入非数组的调用方。

**用户要做什么**：`toMap()` → `assoc()`（行为一致）；`merge()` 的调用方确认第一个参数是数组。

#### M17 `helper` 的 `ConfigAwareTrait::$config` 为不可空类型（**v0.9.0 起即已生效**） {#m17}

| 项 | 内容 |
|---|---|
| 依据 | 该 trait 自 monorepo 迁移提交 `e2b1aedf`（v0.9.0）引入时即为 `protected ConfigInterface $config;`（非 `?ConfigInterface`），**RC1 周期内没有新增改动** |
| 变更 | `protected ConfigInterface $config;`（typed property，未初始化前访问会抛 `Error`） |

**影响用户**：**从 v0.9.0 ~ v0.9.3 升级上来的用户不受影响**——他们已经在这条约束下运行。
本条对「v0.8 → v0.9」的升级者有意义（见
[v0.9 迁移说明第十节](./migration-v0.9.md)），此处保留是为了与该文档对齐。

**用户要做什么**（仅当你的类重新声明了该属性）：

- 重新声明 `protected ?ConfigInterface $config = null;` 会与 trait 的属性声明冲突，需删除该声明；
- `setConfig()` 之前访问 `$this->config` 会抛
  `Error: Typed property ... must not be accessed before initialization`（原先返回 `null`）。

> 附带影响：`ConfigAwareTrait` 使用方若在构造期读取 `$this->config`，需要改为在
> `setConfig()` 之后读取。

### 1.3 默认值变更 {#defaults}

#### M8 `web` 会话 Cookie 的 `HttpOnly` 缺省值由 `false` 改为 `true` {#m8}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `94da13bb`（配置层改为显式配置，默认 HttpOnly + SameSite=Lax）与 `413c45e1`（工厂层缺省值修正为 `true`）；实现见 `web/src/session/CacheStoreSessionFactory.php:75`、`web/src/session/CacheStoreSession.php:42` |
| 变更 | v0.9.3 的会话 Cookie 属性读自 PHP ini（`session.cookie_httponly` 默认关闭 → **实际不输出 HttpOnly**）；RC1 起改为**框架显式配置项**，缺省 `HttpOnly=true`、`SameSite=Lax`、`Path=/`，`Secure` 缺省 `null`（按请求是否 https 自动决定） |

新配置项（`application.web.session.*`，对应环境变量见括号）：

| 配置键 | 环境变量 | 缺省值 |
|---|---|---|
| `cookie_httponly` | `WEB_SESSION_COOKIE_HTTPONLY` | `true` |
| `cookie_secure` | `WEB_SESSION_COOKIE_SECURE` | `null`（按请求 scheme 自动） |
| `cookie_samesite` | `WEB_SESSION_COOKIE_SAMESITE` | `Lax` |
| `cookie_path` | `WEB_SESSION_COOKIE_PATH` | `/` |
| `cookie_domain` | `WEB_SESSION_COOKIE_DOMAIN` | `null` |

**影响用户**：**依赖前端 JavaScript 读取会话 Cookie 的项目**（例如把会话 ID 塞进
CSRF token、埋点、或 SPA 的会话续期逻辑）——这类前端会**全部失效**。

**用户要做什么**：

- 需要旧行为（允许 JS 读取）：显式配置
  `application.web.session.cookie_httponly = false`（或环境变量 `WEB_SESSION_COOKIE_HTTPONLY=false`）；
- TLS 在反向代理终止时请求 scheme 为 `http`，此时**不会**自动输出 `Secure`；
  需要显式设置 `WEB_SESSION_COOKIE_SECURE=true`。

#### M9 `rpc` 的 `Retry` 中间件默认不再重试任何方法 {#m9}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `72fa956d`；实现见 `rpc/src/client/middleware/Retry.php:43` |
| 变更 | 构造函数第三参 `$idempotentPatterns` 缺省值由 `['*']` 改为 `[]`；同时新增第四参 `?\Closure $sleep`（等待函数，单位秒），未注入时在 Swoole 协程内自动用 `\Swoole\Coroutine::sleep()`，否则沿用 `usleep()` |

| 场景 | v0.9.3 | v0.9.4-RC1 |
|---|---|---|
| `new Retry(3, 100)` | 重试**所有**方法 | **不重试任何方法** |
| `new Retry(3, 100, ['get*'])` | 只重试 `get*` | 只重试 `get*`（不变） |

**影响用户**：显式配置了 `Retry` 中间件但没有声明 `idempotentPatterns` 的项目。
**超时 / 连接故障从「自愈重试」变成「直接失败」**。

**用户要做什么**：显式声明幂等方法模式，例如 `new Retry(3, 100, ['get*'])`；
确实要对所有方法重试时显式写 `['*']`（请自行评估重复下单 / 重复扣款风险）。

> `Retry` 不在 RPC 客户端的默认中间件链里（默认链只有服务发现 + 用户配置项，
> 见 `rpc/src/RpcClientConfiguration.php:235`），因此只影响**显式配置过**的项目。

#### M24 `rpc` 服务端中间件配置键复数化：`middleware` → `middlewares` {#m24}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `cca97c7c`（键名统一）与 `2767a9ca`（OTel 注册时迁移旧键）；实现见 `rpc/src/RpcServerConfiguration.php:200` |
| 变更 | 服务端中间件列表的首选配置键由 `application.rpc.server.middleware`（单数）改为 `application.rpc.server.middlewares`（复数），与客户端 `application.rpc.default.middlewares` 对齐。**单数键仍被兼容读取**（仅当复数键不存在时回退） |

**影响用户**：用旧单数键 `application.rpc.server.middleware` 配置服务端中间件的项目。

**用户要做什么**：把配置键改成 `middlewares`（推荐），或保持单数键不动——单数键在
RC1 仍然生效，只是已标记为迁移期兼容项，计划在下个大版本移除。

> 特别说明：`2767a9ca` 修复了一个会让**旧单数键配置的中间件被静默挤出**的场景
> （开启 OTel 埋点时，OTel 把 `TraceRpcServer` 写进复数键后，读取端因「复数键优先」
> 而不再看单数键）。RC1 起旧配置会被正确保留，但**仍建议统一到复数键**。

#### 额外核实：Redis 驱动 `allowed_classes` 缺省值由 `true` 收紧为 `false` {#x1}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `d633bdf4`；实现见 `cache/src/stash/driver/RedisDriver.php:73` 与 `cache/src/CacheConfiguration.php:363` |
| 变更 | `RedisDriver` 的 `allowed_classes` 缺省值由 `true` 改为 `false`（`CacheConfiguration` 装配层同样默认 `false`）。白名单外的对象反序列化为 `__PHP_Incomplete_Class`，读取**按 miss 处理**并记录 warning 日志 |

**影响用户**：在 Redis 里缓存了**对象**（不是标量 / 数组）的项目——升级后这些条目
按未命中处理（拿不到值）。

**用户要做什么**：把涉及的类列入 `application.cache.redis.allowed_classes` 白名单
（支持精确类名与 `App\Dto\*` 形式的通配前缀混用；裸 `"*"` 是非法配置，
想放行一切请显式写 `true`）。

> `SwooleTableCache` / `Ephemeral` 维持缺省 `true`（进程内存储不构成跨信任边界）。
> 另外，[v0.9 迁移说明](./migration-v0.9.md)已把这条写进「v0.9 的变更」，
> 但 **v0.9.0 ~ v0.9.3 实际发布的代码缺省值是 `true`**——以本页为准。

### 1.4 依赖与环境变量约束变更 {#constraints}

#### M18 `db` 的 `OTEL_INSTRUMENTATION_DB_ENABLED` 必须严格等于 `'true'` 才启用 {#m18}

| 项 | 内容 |
|---|---|
| 依据 | `db/src/DbConfiguration.php:217`；该判断随 OTel 重构提交 `ea503994` 引入 |
| 生效版本 | **v0.9.2 起即生效**——`v0.9.3` 与 RC1 的该行代码完全一致（`git diff v0.9.3 HEAD -- db/src/DbConfiguration.php` 无差异）。RC1 周期内**没有**改动这条判断 |
| 变更 | 启用条件为 `'true' !== env('OTEL_ENABLED', 'false') \|\| 'true' !== env('OTEL_INSTRUMENTATION_DB_ENABLED', 'true')`——即**只有字面量字符串 `true`（小写、无空格）才视为启用** |

> 补充背景：db 包的 OTel 埋点（`kuiper\db\otel\TraceDbQuery`）本身是 **v0.9.2 新增**的
> （`git diff v0.9.1 v0.9.2 --stat -- db/` 新增 309 行），v0.9.0 / v0.9.1 的 db 包没有
> 埋点代码、也没有这个开关。因此从 v0.9.0 / v0.9.1 升上来的用户需要知道这条；从
> **v0.9.3** 升上来的用户不受影响。

RC1 的取值判定（v0.9.2 / v0.9.3 与此一致）：

| 环境变量取值 | 是否启用 DB 埋点 |
|---|---|
| 未设置 | 启用（缺省 `true`） |
| `true` | 启用 |
| `TRUE` / `True` | **不启用** |
| `1` / `yes` / `on` | **不启用** |
| `false` / `0` | 不启用 |

**影响用户**：用 `OTEL_INSTRUMENTATION_DB_ENABLED=1` 或 `=TRUE` 打开 DB 埋点的项目——
**埋点会静默失效**（不报错，只是不上报）。

**用户要做什么**：把取值改成严格的小写 `true`。
（框架内已有更严格的布尔解析工具 `kuiper\helper\env_bool()`，本条为遗留写法。）

#### M19 依赖约束变化 {#m19}

| 依赖 | v0.9.3 | v0.9.4-RC1 | 依据 |
|---|---|---|---|
| `symfony/dotenv`、`symfony/event-dispatcher`、`symfony/runtime` | `^7.3` | `^6.4 \|\| ^7.4` | `b90e802b` |
| `symfony/console`、`symfony/serializer`、`symfony/cache`（require-dev） | `*` / `^6.0` | `^6.4 \|\| ^7.4` | `b90e802b`、`4a7bd750` |
| `aura/sqlquery` | `^3.0` | `^3.0 \|\| ^7.0` | `f7b4f47f` |

**symfony 收紧的动机（安全）**：

- `symfony/runtime`：`CVE-2024-50340`（以及其补丁绕过 `CVE-2026-46626` /
  `CVE-2026-47767`，Web 请求可改写 `APP_ENV` / `APP_DEBUG` / `APP_PROJECT_DIR`）
  的修复版本为 **6.4.51 / 7.4.12**；原约束 `^6.4 || ^7.0` 允许解析到已 EOL 且无补丁的
  7.1 / 7.2 / 7.3，下游会装到带漏洞的版本。7.4 是安全支持至 2029-11 的维护线。
- `symfony/serializer`：5 个公告（`CVE-2026-133761`、`CVE-2026-133752`、
  `CVE-2026-121623`、`CVE-2026-122053`、`CVE-2026-118515`）的修复版本为
  **7.4.24**（底层修复自 7.4.23 起）。
- 7.1 / 7.2 / 7.3 已 EOL，无补丁可用，因此**不再支持**。

**aura/sqlquery 放宽的动机与注意事项**：

- 7.x 要求 **PHP ^8.4**，因此 composer 会随 PHP 版本隐式选择：PHP 8.2 → aura 3.x，
  PHP 8.4+ → aura 7.x；
- aura 7.x 把 SQL 里的 `?` 改写为 `:__N__` 形式的命名占位符；
- aura 7.x 的 `Sqlite\Select` **不再支持 `forUpdate()`**。

**用户要做什么**：

- 依赖 `symfony/*` 的项目：执行 `composer update symfony/*` 后确认锁到的版本
  ≥ 6.4.51 / 7.4.24；仍停留在 7.0 ~ 7.3 的项目需要显式升级到 7.4 或退回 6.4；
- 使用 `aura/sqlquery` 的项目：在 PHP 8.4+ 上升级后检查生成的 SQL 占位符
  （`?` → `:__N__`）与 `forUpdate()` 的使用。

#### M21 PHP 版本下限统一为 `^8.2` {#m21}

| 项 | 内容 |
|---|---|
| 依据 | `kuiper/otel` 依赖 `open-telemetry/sdk ^1.18`，而 `open-telemetry/sdk` 要求 `php: ^8.2`；CI 矩阵最低列为 PHP 8.2 |
| 变更 | 各子包的 `composer.json` 中 `php` 约束统一为 `^8.2`（根包为 `>=8.2`） |

::: warning 与当前代码的差异
本文档撰写时，仓库内各子包 `composer.json` 仍声明 `php: ^8.1`（根包 `>=8.1`）。
**发版前需要由依赖任务统一收紧为 `^8.2`**——本文档按发布目标（`^8.2`）撰写，
以发版时的实际 `composer.json` 为准。
:::

**影响用户**：跑在 PHP 8.1 上的项目。

**用户要做什么**：升级到 PHP 8.2 及以上（推荐 8.2 LTS 或更高的 8.x）。
PHP 8.1 已于 2025-12 结束安全支持。

#### M22 `predis/predis` 与 `cuyz/valinor` 从硬依赖改为可选 {#m22}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `e053219c`（predis 降为 suggest）、`17f8c4b7`（valinor 降为 suggest，关闭 TODO #11）；另 `750634c4` 已把 `ext-redis` 降为 suggest（v0.9.3 已发布） |
| 变更 | `kuiper/cache` 的 `predis/predis` 与 `kuiper/serializer` 的 `cuyz/valinor` 从 `require` 移到 `suggest`，**安装这两个包时不再自动装上** |

**影响用户**：只装 `kuiper/cache` / `kuiper/serializer` 但**不使用** predis / valinor 的项目
（安装体积变小，无影响）；依赖 predis 连接 Redis、或用 valinor 做 serializer 的项目
（现在必须显式安装）。

**用户要做什么**：

```bash
# 需要 Predis 连接（RedisFactory::createConnection 支持；redis Bean 仍需 ext-redis）
composer require predis/predis

# SERIALIZER_TYPE=valinor 时必需
composer require cuyz/valinor
```

> 根包 `composer.json`（monorepo 聚合包）仍把 `predis/predis` 列在 `require` 中，
> 那是仓库自身的开发依赖，与**各子包**对下游的约束不是一回事。

### 1.5 行为变更 {#behavior}

#### M20 `cache` 新增 `#[Cacheable]` 属性：自动收集进 Redis 白名单 {#m20}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `0cacdb67`；属性类见 `cache/src/attribute/Cacheable.php`，合并逻辑见 `cache/src/CacheConfiguration.php:363` |
| 变更 | 新增 `kuiper\cache\attribute\Cacheable` 属性：被 `component_scan` 扫到的 `#[Cacheable]` 类名会自动并入 `application.cache.redis.allowed_classes` 白名单（等价于手动列出该类）。该属性是**纯元数据**（实现 `PureMetadataComponentInterface`），标注类不会被注册为容器 bean |

白名单的三源合并语义（`CacheConfiguration::resolveAllowedClasses()`）：

| 手动配置 `allowed_classes` | 扫描到的 `#[Cacheable]` | 结果 |
|---|---|---|
| `true` | 任意 | `true`（显式 true 优先） |
| `false`（含缺省） | 无 | `false`（信任边界不放开） |
| `false`（含缺省） | 有 | 扫描到的类名（标注类自动放行） |
| 数组 | 任意 | 手动条目 ∪ 扫描类名 |

**影响用户**：给缓存对象加 `#[Cacheable]` 的项目。

**用户要做什么**：给需要缓存的对象类加上 `#[Cacheable]` 即可。按
`CacheConfiguration::resolveAllowedClasses()` 的合并语义，**即使 `allowed_classes`
保持缺省 `false`**，只要扫描到了 `#[Cacheable]` 类，白名单就会变成这些类名——
不需要额外改配置。

需要注意两个边界：

- 该合并只发生在 **`CacheConfiguration` 装配期**。如果项目绕开容器、直接
  `new RedisDriver(...)` 并显式传 `allowed_classes => false`，属性不会被读取，
  此时仍需手工维护白名单；
- **扫描范围仅覆盖 `component_scan` 注册的命名空间**——`DateTimeImmutable` 等内置类
  （或未被扫描到的类）仍需手动列入白名单。

> 未标注 `#[Cacheable]` 的缓存对象保持默认行为：`allowed_classes=false` 时按 miss 处理
> 并记录 warning 日志。

#### M23 `web` 的三处安全加固与新配置入口 {#m23}

| 项 | 变更 | 依据 |
|---|---|---|
| 新增 `trusted_proxies` 配置入口 | `application.web.trusted_proxies`（环境变量 `WEB_TRUSTED_PROXIES`），支持 IP 与 CIDR 网段、逗号分隔；装配期统一绑定到 `RemoteAddress::setTrustedProxies()` | `0fc43d3d` |
| 会话反序列化禁对象 | 无签名 / 无加密的会话在反序列化时使用 `allowed_classes => false`；含对象的键**被直接丢弃并告警**（而不是抛 `UnauthorizedException`） | `991b89dc`、`098e8995` |
| 生产环境强制禁用堆栈显示 | 非开发环境**无条件**强制 `include_stacktrace = never`；配置为非 `never` 时只保留 `E_USER_WARNING` 提醒 | `c529a356` |

**影响用户**：

- `trusted_proxies`：反向代理部署的项目。**不配置的话所有请求会共享 `REMOTE_ADDR`
  一个限流桶**（限流形同虚设），客户端 IP 也会取错。RC1 起可信代理下客户端 IP
  **从右向左**解析并放开限流键的私网过滤（`94bdcb23`、`a5deeb48`）。
- 会话禁对象：会话里存放了对象（如直接存 `Auth::getIdentity()` 返回的用户对象）的项目，
  升级后**该键会被丢弃、用户被要求重新登录**。请改为在会话里存标量 / 数组。
- 堆栈显示：生产环境依赖错误响应里的堆栈做排障的项目。RC1 起生产环境不再返回堆栈，
  请改用 `APP_ENV=dev` 或在 CI / 预发环境复现。

**用户要做什么**：按上表逐项核对配置。

### 1.6 其它已核实的 API 收紧 {#others}

以下变更同样影响下游，一并列出（均已逐条与源码核对）：

| 变更 | 依据 | 影响 |
|---|---|---|
| `kuiper\db\constants\ErrorCode`、`SqlState` 声明为 `final` | `d3767990` | 继承这两个常量类的代码编译错误 |
| `kuiper\db\exception\MetaModelException` 之外的 db 异常统一走 `kuiper\db\exception\Exception` 标记接口 | `649dcba3` | 捕获 `DataAccessException` 等的具体异常类型的代码需复核 |
| `kuiper\reflection\ReflectionException` 基类改为继承 `\RuntimeException` | `eadab2e8` | 与 M4 同类的层级变化 |
| `kuiper\rpc\server\Service` 的服务端中间件键复数化（见 M24） | `cca97c7c` | 见 M24 |
| `kuiper\otel\Telemetry` 的 5 个投机性公共方法标注 `@deprecated` | `7da6ef47` | 调用方需改用正式入口 |
| `kuiper\di\ComponentTrait` 标注废弃 | `30f470e7` | 使用该 trait 的自定义组件需调整 |
| `kuiper\db\Connection::isRetryableError()` 弃用（与 `ErrorCode::isRetryable` 重复） | `dea46f02` | 改用 `ErrorCode::isRetryable()` |
| `kuiper\rpc` 的零引用 SPI 类标注 `@deprecated` | `0fc95a08` | 调用方需迁移到正式入口 |
| `kuiper\cache\SwooleTableCache` 的未用访问器标注 `@deprecated` | `f8c0cc81` | — |
| `kuiper\resilience` 的 `maxWaitDurationInHalfOpenState` 配置项标注废弃 | `db5f59fe` | — |

---

## 二、新增能力（与本次预览相关） {#added}

| 能力 | 说明 | 依据 |
|---|---|---|
| `#[Cacheable]` 属性 | 见 M20 | `0cacdb67` |
| `trusted_proxies` 配置入口 | 见 M23 | `0fc43d3d` |
| `db` 的 `Criteria::getNamedBindValues()` | 按列名键控的绑定值 | `29e1e251` |
| `db` 的 `Criteria::orderBy()` 支持键值对形态 | — | `985dc235` |
| `cache` 的 `SingleFlightCache`（防击穿）、`AtomicCache` 原子操作、`TtlJitter` | 跨进程一致性增强 | `edc3337e`、`88da1236` |
| `db` 支持 `aura/sqlquery 7.x` | 见 M19 | `f7b4f47f` |
| `http-client` 的 `HttpClientException` 增加状态码与响应访问器 | — | `6572a166` |
| `swoole` 的 `PoolExecutor` | 见 M11 | `02801086` |
| `web` 的 `FixedWindowRateLimiter` | 见 M14 | `a6926049` |

---

## 三、RC 预览版安装步骤 {#upgrade}

### 3.1 前置条件

- [ ] PHP 升级到 **8.2+**（见 M21；8.1 已停止安全支持）
- [ ] 确认所有 `symfony/*` 依赖已升级到 **≥ 6.4.51 或 ≥ 7.4.24**（见 M19）
- [ ] 备份 `composer.json` 与 `composer.lock`：
  ```bash
  cp composer.json composer.json.bak
  cp composer.lock composer.lock.bak
  ```
- [ ] 确认 CI / 预发环境可跑通 `vendor/bin/phpunit --testsuite unit`

### 3.2 Composer 命令序列

Kuiper 是 monorepo，**按组件独立发包**，需要逐包显式安装。包清单与
[安装指南](./installation.md)一致（另含 `kuiper/helper`，它被几乎所有子包依赖，
通常无需显式安装）。

```bash
# ① 允许 RC 这类 non-stable 版本（0.9.4-RC1 落在 ^0.9 区间内，但 RC 是
#    non-stable，必须显式写版本号并放开稳定性约束）
composer config minimum-stability dev
composer config prefer-stable true

# ② 显式安装 RC1 版本：逐包写完整版本号
#    （把下面用不到的包删掉，只装你真正用到的）
composer require \
  "kuiper/runtime:0.9.4-RC1" \
  "kuiper/di:0.9.4-RC1" \
  "kuiper/helper:0.9.4-RC1" \
  "kuiper/event:0.9.4-RC1" \
  "kuiper/logger:0.9.4-RC1" \
  "kuiper/serializer:0.9.4-RC1" \
  "kuiper/reflection:0.9.4-RC1" \
  "kuiper/web:0.9.4-RC1" \
  "kuiper/rpc:0.9.4-RC1" \
  "kuiper/cache:0.9.4-RC1" \
  "kuiper/db:0.9.4-RC1" \
  "kuiper/swoole:0.9.4-RC1" \
  "kuiper/otel:0.9.4-RC1" \
  "kuiper/resilience:0.9.4-RC1" \
  "kuiper/http-client:0.9.4-RC1" \
  "kuiper/console:0.9.4-RC1"

# ③ 按需补装被降为可选的依赖（见 M22）
composer require predis/predis      # RedisFactory::createConnection 支持的 Predis 连接
composer require cuyz/valinor      # SERIALIZER_TYPE=valinor 时必需

# ④ 其它按需的可选依赖
composer require guzzlehttp/guzzle nyholm/psr7 twig/twig

# ⑤ 统一刷新锁文件（让 symfony / aura 等间接依赖也升到位）
composer update --with-all-dependencies
```

**安装顺序建议**：先装基础包（`runtime` / `di` / `helper` / `event` / `logger` /
`serializer` / `reflection`），确认项目能正常启动，再装业务包（`web` / `rpc` /
`cache` / `db` / `swoole` / `otel` / `resilience` / `http-client` / `console`）。
每装一组就跑一次 `composer validate` 与单元测试，便于定位是哪个包引入的问题。

::: tip 子包之间的版本约束无需放宽
各子包的 `composer.json` 把互相依赖声明为 `^0.9`（例如 `kuiper/web` 要求
`kuiper/di: ^0.9`）。**0.9 系列尚未正式发布，RC 与正式版同属 `^0.9` 区间**，
`0.9.4-RC1` 天然满足 `^0.9`——子包间依赖**不需要**改成 `^0.9 || ^0.10`。

发版前确认各子包解析到同一版本即可；验证方法：

```bash
composer show kuiper/web | grep requires
# 输出里 kuiper/di 应显示 0.9.4-RC1，而不是 0.9.x
```
:::

### 3.3 安装后自检

```bash
# 版本核对：确认各 kuiper 包都落在 RC1
composer show | grep kuiper/

# 依赖与安全核对
composer validate --strict
composer audit

# 单元测试 + 集成测试
vendor/bin/phpunit --testsuite unit
vendor/bin/phpunit --testsuite integration

# 静态检查
vendor/bin/phpstan analyse
```

---

## 四、0.9 正式发布前的收尾清单 {#checklist}

::: tip 这份清单的用途
0.9 系列尚未正式发布，本清单不是「从稳定版升级」的迁移指南，而是
**0.9 正式发布前必须收尾的项**：每一项都对应一次接口 / 默认值收紧，
在 v0.9.4 正式版发布前确认处理完，避免下游在正式版上再遇到断裂。
:::

### 4.1 必做项（不做会直接报错或行为不正确）

- [ ] **M1** 清理 `ObjectConverter` 引用。
  *验证*：`grep -rn "ObjectConverter" src/ app/ 2>/dev/null` —— 应只剩
  `JsonObjectConverter` 的匹配；再用 `grep -rn "use kuiper\\\\db\\\\converter\\\\ObjectConverter"`
  确认无残留 `use` 语句。
- [ ] **M2** 清理 `BeforePersistEvent` / `AfterPersistEvent` / `AbstractPersistEvent`。
  *验证*：`grep -rn "BeforePersistEvent\|AfterPersistEvent\|AbstractPersistEvent" src/ app/`
  应无输出。
- [ ] **M3** 清理 `ConnectionFactoryInterface`。
  *验证*：`grep -rn "ConnectionFactoryInterface" src/ app/` 应无输出。
- [ ] **M4** 复核 `MetaModelException` 的捕获层级；`ErrorCode` / `SqlState` 不可再继承。
  *验证*：`grep -rn "catch (\\\\Exception" src/` 与 `grep -rn "catch (\\\\RuntimeException" src/`
  逐条复核；`grep -rn "extends ErrorCode\|extends SqlState" src/` 应无输出。
- [ ] **M5** `#[Repository]` 不可再继承。
  *验证*：`grep -rn "extends Repository\b" src/` 应无输出；`vendor/bin/phpstan analyse` 0 error。
- [ ] **M6** `$attr->value` 改为 `$attr->getValue()`。
  *验证*：`grep -rn "\->value" src/ | grep -i "enumerated"` 应无输出。
- [ ] **M7** 删除实体属性上的 `#[Enumerated]`。
  *验证*：`grep -rn "#\[Enumerated" src/ app/` 应无输出；启动应用时不应再出现
  `E_USER_DEPRECATED: ... uses deprecated #[Enumerated] attribute`。
- [ ] **M8** 确认会话 Cookie 的 `HttpOnly` 需求（前端是否要读会话 Cookie）。
  *验证*：抓一次真实响应，确认 `Set-Cookie` 头是否含 `HttpOnly`；
  需要旧行为时显式设 `WEB_SESSION_COOKIE_HTTPONLY=false`。
- [ ] **M9** 给 `Retry` 中间件显式声明 `idempotentPatterns`。
  *验证*：`grep -rn "new Retry(" src/ config/` 逐处确认第三个参数；
  跑 RPC 客户端测试确认超时场景按预期重试（或按预期不重试）。
- [ ] **M10** PHP 8.4+ 上移除 `writeProxiesToFile(true, ...)`。
  *验证*：`grep -rn "writeProxiesToFile" src/ config/`；PHP 8.4+ 启动不应抛
  `InvalidArgumentException`。
- [ ] **M11** `PoolHelper::call()` 改为 `PoolExecutor::withConnection()`。
  *验证*：`grep -rn "PoolHelper" src/` 应无输出；`grep -rn "PoolExecutor::withConnection" src/`
  确认新写法。
- [ ] **M12** 自定义 `ChannelInterface` 实现补 `waitingConsumers(): int`。
  *验证*：`grep -rn "implements ChannelInterface" src/` 逐个确认方法齐全；
  跑 `vendor/bin/phpunit --testsuite unit --filter Swoole`。
- [ ] **M13** 直接实现 `DriverInterface` 的第三方驱动补 `delete()`。
  *验证*：`grep -rn "implements .*DriverInterface" src/ vendor/ 2>/dev/null` 逐个确认；
  继承 `AbstractDriver` 的驱动无需改动。
- [ ] **M14** `SlidingWindowRateLimiter` 改为 `FixedWindowRateLimiter`。
  *验证*：`grep -rn "SlidingWindowRateLimiter" src/ config/` 应无输出。
- [ ] **M15** 去掉 `ComponentScanner::register()` 调用。
  *验证*：`grep -rn "ComponentScanner::register" src/` 应无输出。
- [ ] **M16** `Arrays::toMap()` 改为 `Arrays::assoc()`；`Arrays::merge()` 只传数组。
  *验证*：`grep -rn "Arrays::toMap\|->merge(" src/` 逐处复核。
- [ ] **M17**（v0.9.0 起即生效）删除重新声明的 `protected ?ConfigInterface $config = null;`。
  *验证*：`grep -rn "?ConfigInterface \$config" src/` 应无输出。
- [ ] **M18** `OTEL_INSTRUMENTATION_DB_ENABLED` 取值改为严格的小写 `true`
  （v0.9.2 起即生效，v0.9.3 用户不受影响；从 v0.9.0 / v0.9.1 升上来才需要处理）。
  *验证*：`grep -rn "OTEL_INSTRUMENTATION_DB_ENABLED" .env* deploy/ 2>/dev/null`
  确认取值；打开 DB 埋点后确认 span 正常上报。
- [ ] **M19** 升级 `symfony/*` 到 `>= 6.4.51` 或 `>= 7.4.24`。
  *验证*：`composer show symfony/runtime symfony/serializer | grep -E "^versions"`；
  `composer audit` 无 security advisory。
- [ ] **M20** 给需要缓存的对象类加 `#[Cacheable]`（若使用）。
  *验证*：`grep -rn "#\[Cacheable" src/` 确认标注类都在 `component_scan` 覆盖的命名空间内；
  读一次对象缓存，确认不再出现 `__PHP_Incomplete_Class` 的 miss warning。
- [ ] **M21** PHP 升级到 8.2+。
  *验证*：`php -v`；`composer show --platform | grep php`。
- [ ] **M22** 显式安装 `predis/predis` / `cuyz/valinor`（若用到）。
  *验证*：`composer show predis/predis cuyz/valinor`；Redis / valinor 相关测试通过。
- [ ] **M23** 配置 `application.web.trusted_proxies`；会话里改存标量 / 数组；
  生产环境确认不再返回错误堆栈。
  *验证*：`grep -rn "WEB_TRUSTED_PROXIES" .env* deploy/`；
  用 `curl -i` 确认生产环境响应体不含堆栈。
- [ ] **M24** 服务端中间件配置键改为 `middlewares`。
  *验证*：`grep -rn "application.rpc.server" config/` 确认键名；
  开启 OTel 埋点后确认中间件链完整（不只剩 `TraceRpcServer`）。
- [ ] **额外（Redis `allowed_classes`）** 把缓存对象的类列入
  `application.cache.redis.allowed_classes` 白名单。
  *验证*：升级后读一次对象缓存，确认不再出现
  `Redis cache entry contains __PHP_Incomplete_Class ... treating as a cache miss` 的 warning。

### 4.2 建议项（有兼容实现，但建议一并处理）

- [ ] 把 `application.rpc.server.middleware` 迁移到 `middlewares`（单数键计划下个大版本移除）。
- [ ] 把 `PoolHelper` 的类级 `@deprecated` 用法清零（该类计划下个大版本移除）。
- [ ] 把 `Arrays::toMap()` 的调用清零（计划在确认无外部使用者后移除）。
- [ ] 把 `ComponentScanner::register()` 的调用清零（无等价公开扩展点）。
- [ ] 复核 `catch (\RuntimeException)` 的覆盖面：db 与 reflection 的异常层级已变化。
- [ ] 复核 `kuiper\otel\Telemetry` 上已废弃的 5 个方法、`ComponentTrait`、
  `Connection::isRetryableError()` 的调用点。

### 4.3 正式发布前的验证建议

- [ ] 用 `COMPONENT_SCAN_CACHE_TYPE=file` 跑一次冷 / 热两次启动，确认组件扫描缓存路径正常。
- [ ] 跑完 `vendor/bin/phpunit --testsuite unit` 与 `--testsuite integration`。
- [ ] 跑 `vendor/bin/phpstan analyse` 确认 0 error。
- [ ] 在预发环境验证：会话登录态、Redis 对象缓存、RPC 超时重试、Web 限流（可信代理场景）。
