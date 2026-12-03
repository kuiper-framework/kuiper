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

::: tip 版本口径：标题写 RC1，条目已按 RC3 核对
本页初版撰写于 v0.9.4-RC1，标题与表格里的「v0.9.4-RC1」列沿用初版措辞；
**条目集合已按 v0.9.4-RC3 逐条核对**（RC1 → RC3 之间的变更并入对应条目，
如 M19 的「v0.9.4 后续 RC（本次批次）」行）。下游实测（support / job-queue /
job-queue-server / ip-server 四个项目）即以 RC3 为准。
:::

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

**`withConnection()` 的语义（适配时值得用测试固定）**：

| 情形 | 行为 |
|---|---|
| 回调正常返回 | `release()` 归还连接，随后返回回调结果 |
| 回调抛 `\Throwable` | `discard()` **永久丢弃**该连接后**原样重抛**异常 |

丢弃不是 bug：长驻 worker 靠这个语义自愈已经损坏的连接（异常连接回到池里
会污染下一次借出）。适配到新入口时，建议补一条测试固定「成功 release /
异常 discard 并重抛」两件事（下游 job-queue 的 `JobQueuePoolTest` 即如此）。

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

#### M25 `db` 的 `StatementInterface` 新增 `getStatement()` / `getBindValues()` / `getStartTime()` {#m25}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `3dd22886`；接口见 `db/src/StatementInterface.php:37`、`:46`、`:51` |
| 变更 | v0.9.3 中 `getStatement()` / `getBindValues()` 只以 `@method` 注解存在（不是真实接口方法），`getStartTime()` 完全不在接口上；RC1 起三者都是**真实的接口方法**。同批新增的 `Criteria::getNamedBindValues()`（新增能力，见 `29e1e251`）依赖这些契约成员 |

**影响用户**：自行实现 `kuiper\db\StatementInterface` 的项目（含 mock、代理实现）——
框架内置的 `Statement` / sharding `Statement` 不受影响。

**失败形态**：**致命错误**——
`Class ... contains 3 abstract methods and must therefore be declared abstract or implement the remaining methods`。

**用户要做什么**：在自定义实现里补齐三个方法：`getStatement(): string`（返回生成的
SQL 文本）、`getBindValues(): array`（键形态取决于占位符——`?` 为整数下标，
`:name` 为参数名）、`getStartTime(): float`（语句创建的微秒时间戳，用于慢查询统计）。

#### M26 `db` 分片的 `StrategyInterface` 新增 `getFields(): array` {#m26}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `5e746435`（分片键数组条件校验随该提交引入）；接口见 `db/src/sharding/StrategyInterface.php:42` |
| 变更 | 接口新增方法 `getFields(): string[]`，语义为「分片规则用到的字段名」，供分片条件校验与路由提示使用 |

**影响用户**：自行实现 `kuiper\db\sharding\StrategyInterface` 的项目。

**失败形态**：**致命错误**（1 个抽象方法未实现）。

**用户要做什么**：在自定义策略里返回分片键字段名列表（内置 `Strategy`
按分片规则 `db/src/sharding/rule/*` 的字段返回，可对照 `db/src/sharding/Strategy.php:71`）。

#### M27 `db` 分片的 `ClusterInterface` 新增 `getConnectionPool(int): ConnectionPoolInterface` {#m27}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `03d12780`（sharding 包健壮性收紧）；接口见 `db/src/sharding/ClusterInterface.php:29` |
| 变更 | 接口新增方法 `getConnectionPool(int $connectionId): ConnectionPoolInterface`——按 `getDb()` 返回的分片库编号取对应连接池 |

**影响用户**：自行实现 `kuiper\db\sharding\ClusterInterface`（或绕开内置 `Cluster`
自建分片集群）的项目。

**失败形态**：**致命错误**（1 个抽象方法未实现）。

**用户要做什么**：实现该方法，把库编号映射到 `ConnectionPoolInterface`
（内置 `Cluster` 用 `ClusterConnectionPool`，可对照 `db/src/sharding/Cluster.php`）。

#### M28 `db` 的 `DateTimeFactoryInterface` 新增 `dateToString(\DateTimeInterface): string` {#m28}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `90fbd99a`（日期格式知识收口到时间工厂）；接口见 `db/src/DateTimeFactoryInterface.php:38`，默认实现见 `db/src/DateTimeFactory.php:49` |
| 变更 | 接口新增方法 `dateToString(\DateTimeInterface $time): string`（仅日期部分），内置实现返回 `Y-m-d` 格式（`DateTimeFactory::DATE_FORMAT`）。`DateConverter`（`db/src/converter/DateConverter.php:21`）已改为依赖该方法，**不再自带格式化逻辑** |

**影响用户**：自行实现 `kuiper\db\DateTimeFactoryInterface` 的项目；以及依赖
`#[Convert(DateConverter::class)]` 落库日期的项目（落库格式跟随工厂）。

**失败形态**：自定义时间工厂 → **致命错误**（1 个抽象方法未实现）；
`DateConverter` 落库日期 → 格式**从各处内联的写法变为工厂统一输出**，
自定义工厂如果输出格式与 `Y-m-d` 不同，落库的日期值会随之变化。

**用户要做什么**：自定义时间工厂补上 `dateToString(): string`；落库日期对格式
敏感（如按 `DATE` 列宽校验、或下游有字符串比较逻辑）的项目，核对工厂输出与列
定义一致。

#### M29 `resilience` 的 `StateStore` 新增 `getAttempts()` / `setAttempts()`，`Counter` 新增 `tryConsume()` {#m29}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `527ca314`（attempts 跨状态恢复保留）与 `f2a7901e`（半开配额原子消费）；接口见 `resilience/src/circuitbreaker/StateStore.php:44`、`:49` 与 `resilience/src/core/Counter.php:63` |
| 变更 | `StateStore` 接口新增 `getAttempts(string $name): int` 与 `setAttempts(string $name, int $attempts): void`（OPEN 等待时长递增退避所需的尝试计数，必须与状态一起持久化）；`Counter` 接口新增 `tryConsume(int $n = 1): bool`（原子消费配额：当前值 >= n 时减去 n 并返回 true，否则不变并返回 false） |

**影响用户**：自行实现熔断器状态存储（`StateStore`）或计数器（`Counter`）的项目
——例如把状态接到自建 Redis / 数据表的存储实现。

**失败形态**：**致命错误**（抽象方法未实现）。注意 `tryConsume()` 不只是签名要求：
在共享后端上「先 get 再 decrement」之间存在并发窗口，会把配额多扣成负数、
半开状态卡死——自定义实现必须**原子**完成判断与递减
（Redis 上用 `DECR` + 返回值判断或 Lua 脚本，参考 `resilience/src/core/Counter.php` 注释）。

**用户要做什么**：补齐接口方法；`tryConsume()` 用后端原子原语实现，不要用
get + decrement 的两步写法。

#### M30 `serializer` 的 JSON 异常族统一为 `MalformedJsonException`（漏捕即 fatal） {#m30}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `75147a7b`；实现见 `serializer/src/Serializer.php:112`、`:116`（空输入 / 超长输入）与 `serializer/src/Serializer.php:438`（`json_decode` 失败）；异常类见 `serializer/src/exception/MalformedJsonException.php` |
| 变更 | v0.9.3 的 `Serializer::fromJson()` 在输入为空 / 超长时抛 `\InvalidArgumentException`，JSON 解析失败时抛 `\JsonException`；RC1 起统一抛 `kuiper\serializer\exception\MalformedJsonException`。异常层级：`MalformedJsonException extends SerializeException extends \Exception`（**与 `\InvalidArgumentException` / `\JsonException` 均无继承关系**） |

异常层级变化：

```
v0.9.3                              v0.9.4-RC1
\InvalidArgumentException           \Exception
  └─（fromJson 空输入/超长）          └─ SerializeException
\JsonException                          └─ MalformedJsonException
  └─（json_decode 失败）                  └─（空输入 / 超长 / JSON 解析失败）
```

**影响用户**：`fromJson()` 的调用方中，用 `catch (\InvalidArgumentException)` 或
`catch (\JsonException)` 处理坏 JSON 的项目。

**失败形态**：**漏捕 → 未捕获异常导致 fatal**。签名不变、不报「接口断裂」，
只有在真实坏 JSON 路径上才会暴露——错误处理测试没有覆盖坏输入的项目最容易踩中。

**用户要做什么**：把 catch 目标改成 `kuiper\serializer\exception\SerializeException`
（覆盖包内全部序列化错误）或更精确的 `MalformedJsonException`；
`catch (\Exception)` 兜底的代码不受影响（`SerializeException` 仍在其下）。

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

#### M31 `rpc` 的 `AuthenticationMiddleware` 新增 `requireExp` 参数且缺省为 `true` {#m31}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `d9363228`；实现见 `rpc/src/server/middleware/AuthenticationMiddleware.php:70`（构造参数）与 `:195`（校验分支） |
| 变更 | 构造函数新增第六个参数 `bool $requireExp = true`。RC1 起，token **不带 `exp` 声明**时直接抛 `AuthenticationException('Token missing exp claim')`；带 `exp` 的 token 校验逻辑不变（`exp < now - leeway` 判过期） |

**影响用户**：签发**不带 `exp`**（即「永不过期」）token 的存量系统。

**失败形态**：**存量无 `exp` 的 token 全部 401**——请求在中间件阶段即被拒，
且失败信息是「Token missing exp claim」，不报错、不降级，表现为「登录后立刻掉线」。

**用户要做什么**（二选一）：

- **推荐**：让签发方补上 `exp` 声明（JWT 的标准做法，也是这条加固的初衷——
  不带 `exp` 的 token 永不过期，本身是安全缺陷）；
- 过渡期兜底：显式构造中间件时传 `requireExp: false`
  （`new AuthenticationMiddleware($secret, 'HS256', 0, $attrs, false)`），
  保留旧的「无 exp 即不过期」语义。**注意这是显式降级**，请尽快改到签发方补 `exp`。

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
| `kuiper/cache` 对 `kuiper/di` 的约束 | `^0.9` | `^0.9.4@RC`（正式版 `0.9.4` 同样满足） | `c9d8d81e` |
| 全部子包对兄弟包 `kuiper/*` 的约束 | `^0.9` | `^0.9.4@RC`（统一抬高，含 require-dev） | v0.9.4 后续 RC（本次批次） |
| **根包 `kuiper/kuiper` 的 `symfony/dotenv`** | `require`（随根包传递给下游） | **`require-dev`（不再由根包直接传递）** | `909a53aa` |
| **`kuiper/runtime` 的 `symfony/dotenv`** | 无声明 | **`require` 硬依赖**（`^6.4 \|\| ^7.4`，兜住 `.env` 静默失效） | 当前分支 |

**symfony 收紧的动机（安全）**：

- `symfony/runtime`：`CVE-2024-50340`（以及其补丁绕过 `CVE-2026-46626` /
  `CVE-2026-47767`，Web 请求可改写 `APP_ENV` / `APP_DEBUG` / `APP_PROJECT_DIR`）
  的组件级修复版本为 **6.4.40 / 7.4.12**——原始公告受影响止于 6.4.x `< 6.4.14`、
  7.1.x `< 7.1.7`，补丁绕过使 6.4 线 `>= 6.4.14, < 6.4.40`、7.4 线
  `>= 7.1.7, < 7.4.12` 重新受影响；packagist 6.4 线实际最高 v6.4.41
  （6.4.51 在该包不存在，旧稿此处串号写作 6.4.51）。原约束 `^6.4 || ^7.0` 允许解析到已 EOL 且无补丁的
  7.1 / 7.2 / 7.3，下游会装到带漏洞的版本。7.4 是安全支持至 2029-11 的维护线。
- `symfony/serializer`：5 个公告（`CVE-2026-133761`、`CVE-2026-133752`、
  `CVE-2026-121623`、`CVE-2026-122053`、`CVE-2026-118515`）的组件级修复版本为
  **6.4.51 / 7.4.24**（受影响区间止于 6.4.50 / 7.4.23，部分公告止于
  5.4.56 / 5.4.57）。kuiper 的整体下限 `>= 6.4.51` / `>= 7.4.24` 由该组件决定
  （runtime 自身下限 6.4.40 / 7.4.12 低于它）。
- 7.1 / 7.2 / 7.3 已 EOL，无补丁可用，因此**不再支持**。

**aura/sqlquery 放宽的动机与注意事项**：

- 7.x 要求 **PHP ^8.4**，因此 composer 会随 PHP 版本隐式选择：PHP 8.2 → aura 3.x，
  PHP 8.4+ → aura 7.x；
- aura 7.x 把 SQL 里的 `?` 改写为 `:__N__` 形式的命名占位符；
- aura 7.x 的 `Sqlite\Select` **不再支持 `forUpdate()`**。

**`kuiper/cache` 收紧对 `kuiper/di` 约束的动机**：`#[Cacheable]` 实现了本次新增的
`PureMetadataComponentInterface`——该接口在 v0.9.0 ~ v0.9.3 的任何已发布版本里都
不存在。约束停留在 `^0.9` 时，只升级 `kuiper/cache` 不升级 `kuiper/di` 的项目会在
DI 扫描到 `#[Cacheable]` 类时报 `Interface not found` Fatal。抬到 `^0.9.4@RC` 后
composer 会明确拒绝缺接口的旧版本（解析失败并报错，而不是静默装上）。

#### 根包不再传递携带 `symfony/dotenv`：下游 `.env` 静默失效 {#m19-dotenv}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `909a53aa`（根包 `require` 改为 16 包第三方依赖的并集，`symfony/dotenv` 移入 `require-dev`） |
| 变更 | v0.9.3 的**根包** `kuiper/kuiper` 在 `require` 里携带 `symfony/dotenv`（`^7.3`），装根包即自动获得；RC 起移入 `require-dev`，不再由**根包直接**传递 |
| 失败形态 | **静默失效**：symfony/runtime 的 `SymfonyRuntime` 只在检测到 `symfony/dotenv` 已安装时才进入 `.env` 加载分支；未安装时该分支被整体跳过（`Symfony\Component\Runtime\Internal\MissingDotenv` 占位类使 `class_exists(Dotenv::class)` 为假），**不抛异常、不给提示**——下游 `composer update` 后 `.env` 里的变量一个都读不到，应用静默回落到各配置项的默认值 |

**后续修正（0.9.4 同批次）**：`kuiper/runtime` 自身已把 `symfony/dotenv`
（`^6.4 || ^7.4`）提为 **`require` 硬依赖**，根包 `require` 同步声明。因此：

- **使用 `kuiper\runtime\Runtime` 引导的应用**（`vendor/autoload_runtime.php`
  入口、`public/index.php` 返回闭包的模式）无需再自行 `composer require symfony/dotenv`
  ——`composer install --no-dev` 的生产镜像也会装到 dotenv，`.env` 默认加载；
- **未用 Runtime 引导的应用**（如 0.8 风格直接由 `kuiper\swoole\Application`
  引导、或自行 `require vendor/autoload.php` 后手工 new 容器）仍**需要自行声明**
  `symfony/dotenv`——这类应用不经过 `SymfonyRuntime::__construct`，框架不再
  替它们加载 `.env`。

**缺失 `.env` 静默跳过（0.9.4 后续 RC 修正）**：dotenv 提为硬依赖后暴露出一个
回归——`SymfonyRuntime` 只要拿到 `project_dir` 就无条件 `bootEnv()` 加载主文件，
项目没有 `.env`（且无 `.env.dist` / `.env.local.php` 编译文件）时直接抛
`PathException` 开箱 Fatal（dotenv 硬依赖前缺失 `.env` 是静默跳过，快速开始的
步骤顺序正好踩中）。`kuiper\runtime\Runtime` 现在在把选项交给 symfony/runtime
之前做存在性探测：项目无 `.env`（含显式 `dotenv_path` 指向不存在的文件、
`dotenv_extra_paths` 中不存在的条目）一律**静默跳过**，恢复旧行为；`.env`
存在时照常加载，`disable_dotenv: true` 关闭加载的语义不变。

下面“用户要做什么”一节按**未用 Runtime 引导**的场景保留；用 Runtime 引导的应用
升级到 0.9.4 后可据此删掉自己多余的 `symfony/dotenv` 声明（保留也无害）。

**影响用户**：通过 `composer require kuiper/kuiper` 安装根包、且靠 `.env` 提供环境变量
（数据库地址、日志路径、OTel 开关等）的项目。用 `vlucas/phpdotenv` 自行加载的
项目不受影响（v0.9.3 根包本来也只把 `vlucas/phpdotenv` 放在 `require-dev`，不传递）。

**用户要做什么**：

```bash
# 依赖 .env 的项目显式声明（约束与框架一致）
composer require "symfony/dotenv:^6.4 || ^7.4"
```

*验证*：`composer show symfony/dotenv` 有输出；启动后确认 `$_ENV` / `$_SERVER`
里有 `.env` 的键（例如 `APP_ENV`）。若 `.env` 未被加载，`kuiper\helper\env()`
会返回各配置项的默认值——**没有异常可依**，只能靠这条验证确认。

::: tip 与 v0.8 → v0.9 迁移说明的关系
[v0.8 → v0.9 迁移说明](./migration-v0.9)的「`.env` 加载」一节讲的是
「v0.8 手工调 `vlucas/phpdotenv` → v0.9 由 symfony/runtime 自动加载」；
那一节默认 dotenv 已被框架携带。本条补的是 **v0.9.3 → v0.9.4** 这一跳：
自动加载机制仍在，dotenv 的传递方式中途变过一次（根包 require → require-dev），
最终由 **`kuiper/runtime` 硬依赖** 兜住——用 Runtime 引导无需再声明，
未用 Runtime 引导仍需自行声明。
:::

::: warning 混版（runtime 7.x + dotenv 6.4 等）是否可用
`kuiper/runtime` 的约束 `^6.4 || ^7.4` 与 `symfony/runtime` 对齐，symfony/runtime
自身对 `symfony/dotenv` 只有 `conflict: <6.4`（即 6.4 及以上任意版本可共存）。
**两种混版实测均正常**（PHP 8.2.35，`runtime/tests` 63 项全绿，含新增的 .env
加载用例）：

| runtime | dotenv | 解析结果 | 运行时 .env 加载 |
|---|---|---|---|
| 6.4.41 | 6.4.45 | ✅ | ✅ |
| 7.4.24 | 7.4.18 | ✅ | ✅ |
| 7.4.24 | 6.4.45（混版） | ✅ | ✅ |
| 6.4.41 | 7.4.18（混版） | ✅ | ✅ |

`SymfonyRuntime` 7.x 调用的 `Dotenv::bootEnv()` / `setProdEnvs()` / `usePutenv()`
在 6.4 中均已存在，混版不会导致 `.env` 加载失败；CI 仍统一用 `--with` 把六个
symfony 组件钉到同一版本线，避免其它未验证的 API 差异。
:::

**其余约束（symfony 收紧 / aura 放宽）的用户要做什么**：

- 依赖 `symfony/*` 的项目：执行 `composer update symfony/*` 后确认锁到的版本
  ≥ 6.4.51 / 7.4.24（整体下限由 `symfony/serializer` 决定，`symfony/runtime`
  自身自 6.4.40 / 7.4.12 起即安全）；仍停留在 7.0 ~ 7.3 的项目需要显式升级到 7.4 或退回 6.4；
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

::: tip 中间库作者：同步声明自身 `php: ^8.2`
require kuiper 的**中间库**（本身也被别的项目 require 的库，如内部的
support / 工具库）应同步收紧自身的 composer.json：`"php": "^8.2"`。
只靠 kuiper 的约束时，PHP 8.1 的下游装到你的库时，报错出现在 kuiper
传递依赖解析的深处（`kuiper/otel → open-telemetry/sdk → php:^8.2`），
难以定位；自己声明 php 下限后，composer 在「装你的库」这一步就给出
明确的不兼容报错（下游库实测实践：补声明后 PHP 8.1 环境第一步即报错）。
:::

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

::: warning 传递依赖它们也会一并消失
「谁需要显式安装」不止看你的直接代码：**其他第三方库若经自己的 require
传递依赖 predis / valinor，`composer update` 后同样会从 vendor 静默消失**
（composer 只在没有任何包 require 它们时才卸载——kuiper 卸掉后，只要还有
第三方库 require 就会保留；真正危险的是「只有 kuiper 在 require」的情况，
此时卸载完全静默）。升级前先检查整树：

```bash
# 无输出 = 只有 kuiper（的旧版本）在依赖它，升级后会消失
composer why predis/predis
composer why cuyz/valinor
```

下游库实测：`kuiper/cache` 旧版本 require predis 时 `composer why` 有输出，
升到 RC 后两者清空——用 Predis 连接（`RedisFactory::createConnection`）或
`SERIALIZER_TYPE=valinor` 的服务需按上面命令显式补装。
:::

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

#### 额外安全提示：`db` 的 `Statement::set()` 字符串分支是 SQL 注入面 {#set-security}

::: danger 用户输入不得经 `set()` 的字符串分支
`Statement::set(string $column, mixed $value)` 的**字符串** `$value` 会被
**原样拼进 SQL**——既不转义，也不绑定（实现见 `db/src/Statement.php:273-277`，
aura 侧的 `setCol()` 见 `vendor/aura/sqlquery/src/AbstractDmlQuery.php`）。

因此 `set('name', $userInput)` 生成的 SQL 形如：

```sql
UPDATE "users" SET "name" = <用户输入原样>
```

- 用户输入是 `abc` 时，`abc` 被数据库当作**列名**解析（不是字符串字面量），
  执行结果不是「写入字符串 abc」，而是「把 abc 列的值复制到 name 列」或
  `no such column: abc`；
- 用户输入含引号或 SQL 片段时，得到的就是**可被利用的 SQL 注入**。

**这条行为在 v0.8 → v0.9 之间没有变化**：字符串分支从来只提供「表达式语义」，
从未提供「绑定语义」。v0.9 改变的只有**非字符串**标量（int / float / bool /
null / `DateTimeInterface`）——它们改走 kuiper 自己的绑定层（占位符 + PDO 绑定）。

安全写法：

```php
// ① 需要写入一个「值」：用标量类型（走绑定层，值不出现在 SQL 文本里）
$statement->set('status', 42);
$statement->set('created_at', $now);      // DateTimeInterface 走绑定层

// ② 需要写入任意字符串（含用户输入）：用 cols()，它始终走 aura 的绑定层
$statement->cols(['name' => $userInput]); // 生成 :name 占位符，值由 PDO 绑定
```

**影响用户**：把用户输入（表单字段、查询参数、上传内容等）直接传给 `set()`
的项目。

**用户要做什么**：把用户输入一律改走 `cols()`，或改用标量类型；
`set()` 的字符串参数只用于**字面量受控的 SQL 表达式**（如 `'NOW()'`、
`':name'`、`'status + 1'`）。
:::

#### M32 `swoole` 的 `PoolConfig` 在构造期拒绝未知选项、非法值与 `min > max` {#m32}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `281010cb`（未知选项与类型不匹配显式抛异常）与 `fec170a0`（选项解析与校验统一为单一规格表）；实现见 `swoole/src/pool/PoolConfig.php:172-181`、`:205`、`:211` |
| 变更 | v0.9.3 的 `PoolConfig` **静默忽略**未知选项，校验也不完整；RC1 起全部选项统一走规格表 `optionSpecs()`，构造期即校验：

| 情形 | RC1 起的失败信息 |
|---|---|
| 未知选项键 | `InvalidArgumentException: Unknown pool option: "xxx"` |
| 类型不匹配（如 `health_check` 传了非 `ConnectionHealthCheckInterface`） | `InvalidArgumentException: xxx must implement ...` |
| 取值越界（如 `connect_timeout = 0`、`max_connections = 0`） | `InvalidArgumentException: Invalid value for xxx: ...` |
| `min_connections > max_connections` | `InvalidArgumentException: minConnections (n) cannot be greater than maxConnections (m)` |

**影响用户**：存量 pool 配置里存在**多余键**、**越界取值**或 **`min > max`** 的项目。
注意键名做了归一化（`connect_timeout` / `connectTimeout` 都能识别），但**拼错的键名**
（如 `connectTimeout` 写成 `conect_timeout`）会被判为未知选项。

**失败形态**：**构造期抛 `InvalidArgumentException`**——连接池装配失败，
应用启动即中断（不等到第一次取连接）。

**用户要做什么**：清理配置里多余 / 拼错的键；把取值调整到规格表允许的区间
（`connect_timeout`、`wait_timeout` 必须 **> 0 且 <= 300**；`max_connections` 必须
**>= 1 且 <= 10000**；`min_connections` **>= 0 且 <= 1000**；
`heartbeat` / `max_idle_time` / `aged_timeout` 为 `-1` 或 **> 0 且 <= 86400**）；
并保证 `min_connections <= max_connections`。逐项范围见
[连接池文档](../modules/swoole/connection-pool.md#配置范围)。

#### M33 `di` 的同接口双组件不再静默覆盖，改抛 `InvalidAttribute` {#m33}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `0c0c07d7`；实现见 `di/src/ComponentDefinitionSource.php:76-84` |
| 变更 | v0.9.3 中，多个 `#[Component]` 类实现同一接口且未指定 `value:` 别名时，**后扫到的组件静默覆盖先扫到的**（解析结果取决于扫描顺序）；RC1 起改为显式抛 `InvalidAttribute`（消息形如 `Ambiguous components for interface X: both A and B declare it. Use #[Component(value: ...)] on one of them to disambiguate.`） |

**影响用户**：多个 `#[Component]` 类实现同一接口的项目（典型：同一接口的多个实现
靠扫描顺序决定注入哪个）。

**失败形态**：抛 `InvalidAttribute`——**但暴露时机从装配期推迟到首次 `get()`**。
`ComponentDefinitionSource` 实现的是 `DI\Definition\Source\DefinitionSource`
（按名惰性求值），因此容器**构建阶段不报错**，直到**第一次从容器取任意 bean**
时才扫描并抛出。对 Web 应用来说，这通常表现为「启动正常、第一个请求 500」。

**用户要做什么**：给其中一个组件显式指定别名消歧，例如
`#[Component(value: 'app.primary_user_repository')]`；
或让两个实现不再共享同一接口。

#### M34 `cache` 的 `deleteItem()` 不再级联失效整个分组 {#m34}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `58b22ef9`（deleteItem 改为精确删除，修复 Ephemeral 前缀误删）；实现见 `cache/src/stash/CacheItemPool.php:176-178`（`clear($key)` → `delete($key)`）与 `cache/src/stash/driver/RedisDriver.php:231-256` |
| 变更 | v0.9.3 的 `CacheItemPool::deleteItem()` 走 `$this->driver->clear($key)`——**键树语义**；RC1 起改走 `$this->driver->delete($key)`——**精确删除单个键**。各驱动的差异如下 |

| 驱动 | v0.9.3 `deleteItem('group.users')` | v0.9.4-RC1 `deleteItem('group.users')` |
|---|---|---|
| `RedisDriver` | `clear()` 删直接键并**递增分组索引** → **整组子键连带失效** | `delete()` 只删该键，**不递增索引**，同组兄弟键继续命中 |
| `Ephemeral` | `clear()` 按**裸前缀匹配**误删（`deleteItem('a')` 连 `ab` / `ac` 都删） | `delete()` 精确删除（修复误删 bug） |
| `FileDriver` | 只 unlink 单个文件（本就无级联） | 不变 |

**影响用户**：把 `RedisDriver` 作为后端、且用 `deleteItem('group.users')` 之类的
分组键来「清掉一整组缓存」的存量应用。

**失败形态**：**静默读到脏数据**——不报错、不抛异常，只是同组其它键不再被失效，
继续命中旧值。这是本批变更里最隐蔽的一条：行为差异只在缓存过期策略与
「删组即清全组」的假设同时存在时才会暴露。

**用户要做什么**：

- 「整组失效」改为直接调用驱动的 `clear($key)`
  （`DriverInterface::clear(?string $key = null)` 保留键树 / 级联语义；
  注意 PSR-6 池的 `clear()` **无参数**，是整池清空，不要混淆）；
- `deleteItem()` / `deleteItems()` 只用于精确删除单个键。

#### M35 `db` 把 SQLSTATE 翻译成领域异常，`catch (\PDOException)` 失效 {#m35}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `b4af0208`；翻译器见 `db/src/exception/PdoExceptionTranslator.php:25-38`，挂载点见 `db/src/Statement.php:659` 与 `db/src/Connection.php:260`、`:263`、`:303`、`:306` |
| 变更 | 执行 / 提交路径上捕获到 `\PDOException` 后先经 `PdoExceptionTranslator::translate()` 翻译：SQLSTATE 为 `23000`（完整性约束冲突）→ `DataIntegrityViolationException`；死锁或锁等待超时（SQLSTATE `40001` 或 MySQL 错误码 `ER_LOCK_WAIT_TIMEOUT` / `ER_LOCK_DEADLOCK`）→ `DeadlockException`；**无法识别时原样返回 `\PDOException`** |

**影响用户**：`catch (\PDOException)` 处理唯一键冲突、死锁重试等场景的项目。

**失败形态**：**漏捕 → 未捕获异常导致 fatal**（签名不变，只有真实触发约束冲突 /
死锁时才暴露）。原本靠 `catch (\PDOException)` 兜住冲突并返回业务错误的代码，
升级后异常会穿透到上层。

**用户要做什么**：改成 catch 领域异常
（`kuiper\db\exception\DataIntegrityViolationException` /
`kuiper\db\exception\DeadlockException`）；
需要兜住全部数据库错误的代码可 catch `kuiper\db\exception\Exception`
（db 包异常的统一标记接口）。

#### M36 `cache` 的 `FileDriver` 校验缓存目录属主并拒绝符号链接 {#m36}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `34b369a8`；实现见 `cache/src/stash/driver/FileDriver.php:92-107`；目录默认值见 `cache/src/CacheConfiguration.php:63`、`:67` |
| 变更 | 缓存目录的可用性检查从「存在即可用」收紧为「存在 **且** 属当前用户 **且** 不是符号链接」：软链目录 → `RuntimeException: 缓存目录不能是符号链接: <dir>`；非当前用户所有 → `RuntimeException: 缓存目录 "<dir>" 不属于当前用户，拒绝使用`；目录权限统一收紧为 `0700` |

> 该检查同时覆盖 **metadata 缓存目录**——`application.cache.metadata` 默认启用
> （`CACHE_METADATA_ENABLED` 缺省 `true`），其默认目录同样按 uid 隔离
> （`sys_get_temp_dir().'/kuiper-metadata-cache-<uid>'`）。

**影响用户**：以下部署形态会在**构造期**失败：

- 容器 / 主机上**用软链**把缓存目录指向共享存储（如 `/data/cache` → NFS 卷）；
- 目录由**另一个 uid** 创建（如以 root 起进程后切用户、或多用户共享 `/tmp` 下的
  历史目录）；
- 部署脚本预先建好目录但属主是部署账号、运行账号是另一个账号。

**失败形态**：**构造期抛 `RuntimeException`，应用启动失败**（不是运行期报错）。

**用户要做什么**：让缓存目录归**运行账号**所有（`chown`）并去掉软链；
需要跨用户 / 跨主机共享缓存时，改用 **Redis 驱动**（`application.cache.redis`）
而不是共享文件目录。

#### M37 `cache` 的 `Ephemeral` 驱动不再接受 `serialized` 选项 {#m37}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `e311e2d8`（未知选项显式抛异常）与 `914dac44`（选项键名统一为 snake_case）；实现见 `cache/src/stash/driver/Ephemeral.php:114-115`，合法键白名单见 `cache/src/stash/driver/Ephemeral.php:25` |
| 变更 | v0.9.3 的 `Ephemeral::setOptions()` 以 **`serialized`** 为首选键（`serialize` 只是兼容别名）；RC1 起选项键统一为 snake_case 白名单 `max_items` / `serialize` / `fill_rate` / `max_lifetime` / `time_factory` / `allowed_classes`，`serialized` 不在其中 → 抛 `InvalidArgumentException: Unknown Ephemeral option: "serialized"` |

**影响用户**：在 `application.cache.memory`（或直接 `new Ephemeral([...])`）里用过
`serialized` 键的存量配置。

**失败形态**：**装配期硬失败**（`InvalidArgumentException`），缓存装配不成功、
应用启动中断。

**用户要做什么**：把 `serialized` 改成 `serialize`（语义一致）；
camelCase 的旧写法（`maxItems` 等）仍作为兼容别名保留，只触发 `E_USER_DEPRECATED`。

#### M38 `web` 新增 `trusted_proxy_hops`：限制可信代理链的剥离层数 {#m38}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `541adc87`；实现见 `web/src/middleware/RemoteAddress.php`（`setTrustedProxyHops()`、`resolveClientIpFromForwarded()`）与 `web/src/WebConfiguration.php` |
| 变更 | 新增配置 `application.web.trusted_proxy_hops`（环境变量 `WEB_TRUSTED_PROXY_HOPS`），缺省 `1`。跳数**含 `REMOTE_ADDR` 本身**：`1` = 只信任直连代理这一层，客户端 IP 取 `X-Forwarded-For` **最右一条**（直连代理追加的对端地址）；链路上每多一层可信代理，跳数加 1。解析从右向左进行，至多剥离「跳数 - 1」条命中可信列表的条目，跳数用尽或遇到非可信地址即停在该地址 |
| 触发条件 | 只有 `application.web.trusted_proxies` 已配置且请求的 `REMOTE_ADDR` 命中可信列表时才采信 `X-Forwarded-For`；未配置可信代理时行为与 v0.9.3 一致（只取 `REMOTE_ADDR`） |

**为什么需要它**：v0.9.3 的解析是「从右向左跳过**所有**命中可信列表的地址」，
没有跳数上限。可信网段较宽时（k8s 常见配置 `10.0.0.0/8` 同时覆盖 ingress 与
Pod 网段），真实 Pod IP 会被当成代理跳过，转而采信攻击者注入的伪造值——
IP 限流键可被完全伪造（全站共用一个限流桶，或定向绕过限流）。

**影响用户**：反向代理部署且配置了 `trusted_proxies` 的项目。

- **默认行为不变**：跳数缺省 `1`，只有直连代理一跳的场景无需改配置；
- **多级可信代理**：链路上有两层可信代理（如 CDN → ingress → 应用）时须显式
  设为 `2`，否则客户端 IP 会取到中间代理的地址（限流粒度变粗，而不是报错）；
- **宽网段告警**：`trusted_proxies` 含 `/8`、`/16` 级别的私网网段（与
  `10.0.0.0/8`、`172.16.0.0/12`、`192.168.0.0/16` 相交、前缀不大于 `16`）时，
  启动期经 `error_log` 输出告警。告警的含义是该网段**同时覆盖了客户端地址段**，
  跳数上限无法修正这个配置错误——应收窄 `trusted_proxies` 到实际代理网段。

**用户要做什么**：核对代理链的实际可信层数，多于一层就把
`trusted_proxy_hops` 调大；收到宽网段告警就收窄 `trusted_proxies`。
配置语义详见 [web 中间件文档](/modules/web/middleware#可信代理跳数-trusted-proxy-hops)。

#### M39 `rpc` 的客户端代理生成修复：带默认值 / variadic / 联合返回类型的接口恢复可用 {#m39}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `51a6eed7`（参数默认值 / variadic / 联合返回类型丢失）、`cd198602`（代理类名掺入接口全限定名摘要，避免同名接口冲突） |
| 变更 | v0.9.3 的 `kuiper\rpc\client\ProxyGenerator` 手工构造 `ParameterGenerator`，丢失了接口签名的细节：① `?string $x = null` 的默认值（生成成必填参数）；② `string ...$parts` 的 variadic（生成成普通数组参数）；③ `: int\|string` 的联合返回类型（被整体省略）。生成的代理与接口签名不兼容，`eval()` 直接 Fatal（`Declaration of ... must be compatible`）。RC1 起保留完整签名，代理类名同时掺入接口 FQCN 摘要 |

**影响用户**：接口带默认值参数 / variadic 参数 / 联合返回类型，且用 `#[RpcClient]`
生成客户端代理的项目。v0.9.3 下这类接口**完全不可用**（生成即 Fatal），
下游可能曾为绕开它改过接口签名。

**用户要做什么**：无需改动；若此前为绕开 Fatal 删过默认值或改过签名，可以
恢复原样。验证：对该接口调一次带默认参数的方法。

#### M40 `swoole` 的连接代理生成修复：`?static` 可空性、`self`/`parent` 解析与不可代理类的提前校验 {#m40}

| 项 | 内容 |
|---|---|
| 依据 | 提交 `5cfbe2ce`（`self`/`parent` 解析为声明类名）、`365f3437`（保留 `?static` 的可空性）、`0bdb3b0c`（生成期提前校验抽象类 / final 构造析构）；生成器版本号 `GENERATOR_VERSION` 由 `3` 升为 `7`（`swoole/src/pool/ConnectionProxyGenerator.php:25`） |
| 变更 | v0.9.3 的连接代理生成器：① `?static` 返回类型被退化成 `static`（返回 `null` 时运行期 `TypeError`）；② `self` / `parent` 不解析为声明该方法的类的 FQCN；③ 抽象类、final 类、含 final 构造 / 析构的目标类会生成出**编译期致命错误**（`E_COMPILE_ERROR`，不可 try/catch）的坏代理；④ 落盘代理的文件名掺入生成器版本号，版本号变化即触发重新生成 |

**影响用户**：自实现 `ConnectionInterface`（或任何走 `ConnectionProxyGenerator::create()`
的连接类）且签名含 `?static` / `self` / `parent` 的项目；以及把连接代理落盘
（`writeProxiesToFile` 路径）的项目。

**用户要做什么**：

- 升级到 RC1+ 后，落盘的旧代理文件会因生成器版本号变化**自动重新生成**，
  无需手动清理代理缓存目录；
- 此前因 `?static` 退化为 `static` 而在运行期遇到 `TypeError` 的场景应已消失；
- 目标类若命中不可代理清单，错误会提前到**生成期**（`InvalidArgumentException`）
  而不是运行期的编译期 fatal——清单与校验时机见
  [连接代理文档](/modules/swoole/connection-pool#哪些类不可被代理)。

#### M41 `RPC_SERVER_CODEC=json` 无法兼容 v0.8 客户端（新增误配告警） {#m41}

| 项 | 内容 |
|---|---|
| 依据 | 跨版本互操作验证（minikube，v0.8 客户端 × v0.9 服务端，报告 §7 对照实验） |
| 变更 | 服务端 `application.rpc.server.codec`（环境变量 `RPC_SERVER_CODEC`）**默认仍是 `tars`**（见 `rpc/src/RpcServerConfiguration.php:88`），本次不改变默认值；新增的是**诊断能力**：显式设 `json` 且收到带 `@extended` 的请求时，服务端记一条 `warning`，提示改回 `tars` |
| 探测依据 | kuiper 自身的 `jsonrpc` 客户端（`AbstractJsonRpcCodec::buildJsonRpcData`）**从不**输出 `@extended`；只有 v0.8 客户端与 `TarsHttpJsonRpcCodec` 会带。因此在 `HttpJsonRpcCodec`（严格 JSON-RPC 形态）收到该字段即可确定对端是 v0.8/TARS 客户端，探测不会误伤合法 json 请求 |

**失败形态（误配时）**：**静默失败**。v0.8 客户端请求带 `@extended`，服务端
按严格 JSON-RPC 返回 `result` 为单值/非数组形态；v0.8 的 `#[JsonRpcClient]`
代理按对象反序列化，取不到字段就落默认值——**客户端不报错、HTTP/RPC 都成功，
但业务字段全空**（报告 §7：国家/省/市为空、经纬度 0）。

::: warning 告警只提示、不阻断
纯 `json` 部署（对端都是 v0.9 及以上客户端）是合法形态，探测**只记 warning**
（同一 codec 实例只记一次，避免高频请求刷爆日志），不会中断服务、也不会改变响应。
看到该告警说明存在版本不匹配的对端，应改回 `RPC_SERVER_CODEC=tars` 或把该客户端升级。
:::

**影响用户**：把服务端显式设成 `RPC_SERVER_CODEC=json`（或
`application.rpc.server.codec = 'default'`）**且**仍有 v0.8 客户端调用的项目。

**用户要做什么**：

- 保持 `RPC_SERVER_CODEC=tars`（默认即如此，滚动升级期**不要**改成 json）；
- 若日志出现上述 warning：确认是否有 v0.8 客户端，有则改回 `tars`，
  待客户端全部升级后再考虑切严格 JSON-RPC；
- 业务侧不要只看 `jsonrpc.error` / HTTP 状态，**关键字段做非空校验**——
  codec 误配的失败形态是空数据而不是报错。

#### M42 错误报文 `error.data` 由 php serialize 改为 JSON（跨版本互操作变更） {#m42}

| 项 | 内容 |
|---|---|
| 依据 | 跨版本互操作验证（minikube，v0.8 ↔ v0.9 四组合矩阵，报告 §6.2 / §6.3）；实现见 `serializer/src/normalizer/ExceptionNormalizer.php` |
| 变更 | JSON-RPC 错误响应里的 `error.data`（base64 编码的异常载荷），v0.8 是 `base64(php serialize(数组))`，**v0.9 改为 `base64(json_encode(数组))`**。载荷内容仍是 `class` / `message` / `code` 三个字段（不含 `file` / `line`） |

**这是本批次唯一破坏跨版本互操作性的报文变更**，且方向不对称：

| 组合 | 行为 | 严重度 |
|---|---|---|
| v0.8 客户端 ← v0.9 服务端 | `unserialize()` 失败并打 `PHP Notice`，随后回退为普通 `ServerException`，**功能不中断** | 告警级 |
| v0.9 客户端 ← v0.8 服务端 | 原实现 `json_decode` 失败直接抛 `UnexpectedValueException`，原始 `class` / `code` 全丢 | **零容忍**（本次修复） |

::: tip v0.9 客户端已向后兼容（本次修复内容）
`ExceptionNormalizer::denormalize` 改为：先按 `base64(json)` 解（v0.9 现路径不变），
失败后回退 `unserialize(base64_decode())` 解 v0.8 报文，两者都失败才抛错。
回退时 `allowed_classes => false` 且吞掉 `unserialize` 的 `Notice`——既不会把远端
报文实例化成任意对象，也不会在严格 `error_reporting` 下把告警升级成致命错误。
**encode 侧仍是 `base64(json)`，格式不回退。**
:::

**影响用户**：滚动升级期 **v0.8 与 v0.9 两代服务端 / 客户端混跑**的项目。

**滚动升级次序**（务必按此执行）：

1. **先升服务端到 v0.9，并保持 `RPC_SERVER_CODEC=tars`**——此阶段 v0.8 客户端
   只会看到 `unserialize` 的 `PHP Notice`，业务功能不受影响（可先用日志过滤屏蔽该
   Notice，或确认 `error_reporting` 未把 Notice 转成异常）；
2. **再升客户端到 v0.9**——客户端升完即两端都是 JSON 报文，Notice 消失。

**不要反向操作**：若先升客户端，v0.9 客户端连旧版 v0.8 服务端时会遇到上述错误报文
解析问题（本次修复已让 v0.9 客户端能降级解析，但升级次序仍应服务端先行，
以把 Notice 窗口缩到最短）。**也不要在过渡期把服务端设成 `RPC_SERVER_CODEC=json`**，
否则 v0.8 客户端会静默拿到空字段（见 [M41](#m41)）。

#### M43 RPC 客户端零配置寻址：未配置 host 时以服务命名空间（ns）为主机名 {#m43}

| 项 | 内容 |
|---|---|
| 依据 | 与 v0.8 行为对齐（v0.8 的 `NamespaceAsHost` 中间件 + `JSONRPC_DEFAULT_PORT=8000`）；实现见 `rpc/src/RpcClientConfiguration.php` 的 `createEndpoint()` / `resolveHost()` |
| 变更 | `application.rpc.default.host` 缺省由 `localhost` 改为**未配置**：客户端没有任何 host 配置时，以它的服务命名空间（ns）作为主机名发起调用；`application.rpc.default.port` 缺省由 `8080` 改为 `8000`（与 v0.8 时代部署一致） |

**这是把 v0.8 的「零配置 RPC 寻址」带回 v0.9**：v0.8 客户端只写
`#[JsonRpcClient(service: 'CorpObj', ns: 'winwin-corp')]` 即可发起调用——k8s
headless Service 以 ns 同名，A 记录把 `winwin-corp` 解析到服务 pod IP，
ns 既是协议命名空间也是网络主机名，全程无 endpoint 配置。v0.9.4 恢复该语义：

```php
// 什么都不用配，请求发往 http://winwin-corp:8000/rpc
#[RpcClient(service: 'CorpObj', version: '1.0', ns: 'winwin-corp')]
interface CorpClient { /* ... */ }
```

**优先级不变，显式配置永远优先**（上覆盖下）：

```text
环境变量 RPC_{NS}_{SERVICE}__HOST / __ENDPOINT
  > #[RpcClient(endpoint: '...')]
    > application.rpc.services[] 匹配项的 host
      > application.rpc.default.host
        > 都没配 → 以 ns 为主机名（接口没写 ns 时回退 localhost）
```

**实现位置与 v0.8 的差异**：v0.8 由 `NamespaceAsHost` 中间件在**请求期**补 host、
端口由装配层注入（`winwin/support` 注册中间件并传 `JSONRPC_DEFAULT_PORT`）；
v0.9 的请求地址在**装配期**固定（每个客户端持有 `Endpoint`），因此等价语义落在
装配层（`RpcClientConfiguration::createEndpoint()`）。`NamespaceAsHost` 中间件
保留并改回 v0.8 语义（endpoint 的 host 为空时用命名空间补齐，`Endpoint` 新增
`withHost()` / `withPort()`），默认挂在客户端链上（服务发现之后）作为运行时兜底——
覆盖手工装配 `RpcExecutorFactory`、自定义中间件替换 endpoint 的场景。

**影响用户与复核动作**：

- **什么也不用做**：接口写了 `ns` 且没配 host 的客户端，升级后自动按 ns 寻址
  （这正是 v0.8 的用法，v0.9.3 快照期间的过渡行为被纠正回来）；
- **要复核**：依赖旧默认值 `localhost:8080` 的客户端（接口没写 ns 或 ns 为空）——
  host 仍是 `localhost`（ns 为空的回退），但**端口由 8080 变成 8000**，
  需要显式配 `application.rpc.default.port: 8080` 或 `RPC_{NS}_{SERVICE}__PORT=8080`
  才能保持原行为；
- **范围**：零配置寻址只作用于 HTTP 协议（v0.9 客户端 `protocol` 只允许 `http`）；
  启用服务发现时服务发现的地址优先，ns 兜底不生效。

**排查项：`.env.dist` 等模板里的遗留 `JSONRPC_CLIENT_*__ENDPOINT`**（实测踩过）：
v0.9 保留了读取 v0.8 前缀 `JSONRPC_CLIENT_{接口全类名}__{KEY}` 的兼容层
（`RpcClientConfiguration` 的 legacy 前缀解析）。如果项目的 `.env.dist` / `.env.example`
里还留着 v0.8 时代的写法，例如
`JSONRPC_CLIENT_<接口>__ENDPOINT=http://127.0.0.1:8000/`，而 `.env` 又恰好缺失，
Symfony Dotenv 会**回退加载 `.env.dist`**——这条显式 endpoint 会静默覆盖零配置寻址，
客户端永远连 `127.0.0.1`（现象是零配置「不生效」但没有任何报错）。
排查：`env | grep JSONRPC_CLIENT_`，或在容器里确认环境变量来源；处置：删除模板里
过时的 endpoint、或显式提供 `.env`。注意这是**优先级链的正常行为**——显式配置优先
于 ns 兜底——问题在于模板把「显式配置」留给了所有人。

详见 [RPC 配置参考的「零配置寻址」](../modules/rpc/configuration.md#零配置寻址-ns-作为主机名)。

### 1.6 其它已核实的 API 收紧 {#others}

以下变更同样影响下游，一并列出（均已逐条与源码核对）：

| 变更 | 依据 | 影响 |
|---|---|---|
| `kuiper\db\constants\ErrorCode`、`SqlState` 声明为 `final` | `d3767990` | 继承这两个常量类的代码编译错误 |
| `kuiper\db\exception\MetaModelException` 之外的 db 异常统一走 `kuiper\db\exception\Exception` 标记接口 | `649dcba3` | 捕获 `DataAccessException` 等的具体异常类型的代码需复核 |
| `kuiper\reflection\ReflectionException` 基类改为继承 `\RuntimeException` | `eadab2e8` | 与 M4 同类的层级变化 |
| `kuiper\rpc\server\Service` 的服务端中间件键复数化（见 M24） | `cca97c7c` | 见 M24 |
| `kuiper\otel\Telemetry` 的 5 个投机性公共方法标注 `@deprecated` | `7da6ef47` | 调用方需改用正式入口；**逐条对照表**见 [otel 配置指南](/modules/otel/configuration#telemetry-门面方法迁移对照-deprecated)；`open-telemetry/*` 自 0.9.4 起是 `kuiper/otel` 的硬依赖，「SDK 可选」的前提已失效（见同页说明） |
| `kuiper\di\ComponentTrait` 标注废弃 | `30f470e7` | 使用该 trait 的自定义组件需调整 |
| `kuiper\db\Connection::isRetryableError()` 弃用（与 `ErrorCode::isRetryable` 重复） | `dea46f02` | 改用 `ErrorCode::isRetryable()` |
| `kuiper\rpc` 的零引用 SPI 类标注 `@deprecated` | `0fc95a08` | 调用方需迁移到正式入口 |
| `kuiper\cache\SwooleTableCache` 的未用访问器标注 `@deprecated` | `f8c0cc81` | — |
| `kuiper\resilience` 的 `maxWaitDurationInHalfOpenState` 配置项标注废弃 | `db5f59fe` | — |

---

## 二、新增能力（与本次预览相关） {#added}

| 能力 | 说明 | 依据 |
|---|---|---|
| RPC 客户端零配置寻址（ns 作为主机名，端口默认 8000） | 恢复 v0.8 的寻址语义，见 M43 | `9b61b0ce`、`d99b0510` |
| `#[Cacheable]` 属性 | 见 M20 | `0cacdb67` |
| `trusted_proxies` 配置入口 | 见 M23 | `0fc43d3d` |
| `trusted_proxy_hops` 配置入口 | 限制 `X-Forwarded-For` 可信链剥离层数，见 M38 | `541adc87` |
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
- [ ] 确认所有 `symfony/*` 依赖已升级到 **≥ 6.4.51 或 ≥ 7.4.24**
  （整体下限由 symfony/serializer 决定；symfony/runtime 自身自 6.4.40 / 7.4.12
  起即安全，见 M19）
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
composer require guzzlehttp/guzzle twig/twig
# PSR-7 实现：kuiper/web 已自带 nyholm/psr7，无需再装；
# 要换实现时 composer require slim/psr7（配 WEB_HTTP_FACTORY=slim）

# ⑤ 统一刷新锁文件（让 symfony / aura 等间接依赖也升到位）
composer update --with-all-dependencies
```

**安装顺序建议**：先装基础包（`runtime` / `di` / `helper` / `event` / `logger` /
`serializer` / `reflection`），确认项目能正常启动，再装业务包（`web` / `rpc` /
`cache` / `db` / `swoole` / `otel` / `resilience` / `http-client` / `console`）。
每装一组就跑一次 `composer validate` 与单元测试，便于定位是哪个包引入的问题。

::: tip 子包之间的版本约束已统一抬到 `^0.9.4@RC`
各子包的 `composer.json` 把互相依赖声明为 `^0.9.4@RC`（例如 `kuiper/web` 要求
`kuiper/di: ^0.9.4@RC`）。安装任一子包时，它依赖的兄弟包都会被锁到
**≥ 0.9.4-RC1**（正式版 `0.9.4` 同样满足），不会再出现「装出 web RC2 +
其余 0.9.3」的版本混搭。验证方法：

```bash
composer show kuiper/web | grep requires
# 输出里 kuiper/di 应显示 0.9.4-RC1 或更高，而不是 0.9.3
```

::: warning `@RC` flag 不会向传递依赖传递
`^0.9.4@RC` 里的 `@RC` 是**内联稳定性 flag**，composer 只在**根 `composer.json` 的
require** 中尊重它；子包 require 里的 `@RC` 对下游**不生效**（按普通 `^0.9.4` 处理，
受根项目 `minimum-stability` 过滤）。因此：

- 只写 `"kuiper/web": "^0.9.4@RC"` 且不设 `minimum-stability`（默认 `stable`）时：
  `kuiper/web` 本身锁 RC，但它 require 的兄弟包约束 `^0.9.4@RC` 的 flag 不生效，
  等价于 `^0.9.4`——0.9.3 stable 满足 `^0.9.4` 前会解析失败。这是约束抬高的预期效果：
  版本混搭从「静默安装」变成「明确报错」，而不是「能装出来」；
- 想让**全量**子包（含传递依赖）都锁在 RC，必须设置：

```bash
composer config minimum-stability RC
composer config prefer-stable true
```

::: tip 0.9.4 stable 已发布——以下 RC 期说明仅适用于历史安装
`v0.9.4` stable 已在 packagist 发布。常规安装直接 `composer require "kuiper/web:^0.9.4"`
即可，无需任何 stability 设置：0.9.4 地板 + stable 满足一切约束，本节与下节的
RC 期规则仅在你需要装 **0.9.4-RC1 ~ RC5** 历史预发布版时才适用。
:::

::: warning prefer-stable 与第三方库夹带的旧约束
`prefer-stable true` 只在「所有 kuiper 包都是**当前项目直接依赖**（`@RC` flag 生效、
0.9.4 地板已抬）」时安全。若依赖链里夹带**已发布的第三方库**（其 composer.json
锁定的是发布时点的旧约束，如仍写 `^0.9`），`prefer-stable` 会把这些传递依赖拉回
0.9.3 stable，造成混装。此时应移除 `prefer-stable`（RC 期允许 kuiper 包落 RC），
或对直接依赖的每个 kuiper 模块显式声明 `^0.9.4@RC` 把地板抬起来，等该库发布
适配 0.9.4 的新版本后再回到 stable 偏好。
:::

正式版发布后 `@RC` 会被收敛掉，届时 `minimum-stability` 可改回 `stable`。
:::

### 3.3 RC 期的稳定性与锁文件实操

上面两条规则落到实际工程里，还有三类容易踩的坑（均来自四个下游项目
0.9.4-RC3 升级实测）：

::: warning 部分包带 `@RC`、其余保持 `^0.9`：装出来的是混装树
`@RC` flag 只在根 require 生效，于是「root 只把部分 kuiper 包写成 `@RC`、
其余保持 `^0.9`」会按根项目 `minimum-stability` 的取值走出两条岔路：

- `minimum-stability=stable`：带 flag 的包锁 RC，其余按 `^0.9` 落 0.9.3（stable）；
  但子包之间互相依赖已统一抬到 `^0.9.4@RC`（flag 在非 root require 不生效，
  按 `^0.9.4` 过滤）——被任何子包约束到的包必须 ≥ 0.9.4-RC（无 stable 可选），
  composer 会**直接解析失败**（上一节 warning 讲的情形）；
- `minimum-stability=dev`（不少项目 RC 期这样配置）+ `prefer-stable: true`：
  根依赖里不写 flag 的包按 prefer-stable 选中 **0.9.3 stable**，被子包约束
  `^0.9.4@RC` 抬高的包落 RC——composer **不报错，装出 0.9.3 与 RC3 的混装树**
  （下游升级实测：复核时发现部分包 0.9.3 残留在 RC3 树里，运行期行为不可预期）。

实践规则：**RC 期间不要用部分 `@RC` flag 拼「刚好够用」的依赖树**，
统一放开稳定性并靠 prefer-stable 收敛：

```bash
composer config minimum-stability rc
composer config prefer-stable true
# 自检：输出里不应再出现 0.9.3
composer show | grep kuiper/
```
:::

**库项目（`composer.lock` 不入库）的 RC 期取舍**：

- 无 lock 时 `composer install` 不可用，CI 必须改用 `composer update`；
- lock 不入库意味着「依赖树由每次安装的时点决定」——库作者本地验证的版本组合
  与 CI / 下游实际拿到的可能不同。RC 期收紧 kuiper 约束（如 `^0.9.4@RC`、
  php `^8.2`）时，**先本地 `composer update` 并跑全量测试，再提交约束**；
  只改约束不重新安装，等于没验证过新约束解析出的树；
- CI 建议加一步版本核对，把解析结果钉在日志里便于事后比对：

```bash
composer show | grep kuiper/   # 期望全部为 0.9.4-RC*
```

**用分支约束装开发版时的命名陷阱**：composer 把 `v0.9` 这类带 `v` 前缀的
版本分支解析成 **`0.9.x-dev`**，而不是 `dev-v0.9`。约束写成
`"kuiper/rpc": "dev-v0.9"` 会静默解析失败（不存在这个版本别名）。直接写
`0.9.x-dev`，或在被引用的仓库 `composer.json` 里加
`"branch-alias": {"dev-v0.9": "0.9.x-dev"}`（下游经 path 仓引入 v0.9 分支时实测踩到）。

### 3.4 安装后自检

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
- [ ] **M19** 升级 `symfony/*` 到 `>= 6.4.51` 或 `>= 7.4.24`
  （整体下限由 symfony/serializer 决定；symfony/runtime 自身自 6.4.40 / 7.4.12
  起即安全）；依赖 `.env` 的项目
  显式 `composer require "symfony/dotenv:^6.4 || ^7.4"`——**用 `kuiper\runtime\Runtime`
  引导的应用从 0.9.4 起可省去这一步**（`kuiper/runtime` 已是硬依赖，
  `composer install --no-dev` 生产镜像也会加载 `.env`）；未用 Runtime 引导
  （如 `kuiper\swoole\Application` 直连）的应用仍需自行声明。
  见 [M19 dotenv](#m19-dotenv)。
  *验证*：`composer show symfony/runtime symfony/serializer | grep -E "^versions"`；
  `composer audit` 无 security advisory；`composer show symfony/dotenv` 有输出，
  启动后 `$_ENV` 里能读到 `.env` 的键。
- [ ] **M20** 给需要缓存的对象类加 `#[Cacheable]`（若使用）。
  *验证*：`grep -rn "#\[Cacheable" src/` 确认标注类都在 `component_scan` 覆盖的命名空间内；
  读一次对象缓存，确认不再出现 `__PHP_Incomplete_Class` 的 miss warning。
- [ ] **M21** PHP 升级到 8.2+；require kuiper 的**中间库**同步声明 `"php": "^8.2"`。
  *验证*：`php -v`；`composer show --platform | grep php`；中间库自己的
  composer.json 含 php 约束（`composer validate` 通过）。
- [ ] **M22** 显式安装 `predis/predis` / `cuyz/valinor`（若用到）；升级前用
  `composer why` 确认没有只经 kuiper 传递依赖它们的第三方库。
  *验证*：`composer show predis/predis cuyz/valinor`；
  `composer why predis/predis` / `composer why cuyz/valinor` 的输出无「仅 kuiper 传递」项；
  Redis / valinor 相关测试通过。
- [ ] **M23** 配置 `application.web.trusted_proxies`；会话里改存标量 / 数组；
  生产环境确认不再返回错误堆栈。
  *验证*：`grep -rn "WEB_TRUSTED_PROXIES" .env* deploy/`；
  用 `curl -i` 确认生产环境响应体不含堆栈。
- [ ] **M24** 服务端中间件配置键改为 `middlewares`。
  *验证*：`grep -rn "application.rpc.server" config/` 确认键名；
  开启 OTel 埋点后确认中间件链完整（不只剩 `TraceRpcServer`）。
- [ ] **M25** 自定义 `StatementInterface` 实现补齐 `getStatement()` / `getBindValues()` / `getStartTime()`。
  *验证*：`grep -rn "implements StatementInterface" src/` 逐个确认三个方法齐全；
  跑 `vendor/bin/phpunit --testsuite unit --filter Db`。
- [ ] **M26** 自定义分片 `StrategyInterface` 实现补 `getFields(): array`。
  *验证*：`grep -rn "implements StrategyInterface" src/` 逐个确认；跑分片相关单元测试。
- [ ] **M27** 自定义 `ClusterInterface` 实现补 `getConnectionPool(int): ConnectionPoolInterface`。
  *验证*：`grep -rn "implements ClusterInterface" src/` 逐个确认；跑分片相关单元测试。
- [ ] **M28** 自定义 `DateTimeFactoryInterface` 实现补 `dateToString(\DateTimeInterface): string`；
  并核对落库日期格式与列定义一致（内置实现输出 `Y-m-d`）。
  *验证*：`grep -rn "implements DateTimeFactoryInterface" src/` 逐个确认；
  对一张含 DATE 列的表执行一次插入，检查落库值格式。
- [ ] **M29** 自定义熔断 `StateStore` 补 `getAttempts()` / `setAttempts()`，自定义 `Counter`
  补 `tryConsume()`（必须用后端原子原语实现）。
  *验证*：`grep -rn "implements StateStore\|implements Counter" src/` 逐个确认；
  跑 `vendor/bin/phpunit --testsuite unit --filter Resilience`。
- [ ] **M30** `fromJson()` 的 `catch (\InvalidArgumentException)` / `catch (\JsonException)`
  改为 `catch (SerializeException)`（或 `MalformedJsonException`）。
  *验证*：`grep -rn "catch (\\\\InvalidArgumentException)\|catch (\\\\JsonException)" src/`
  结合上下文逐处复核；补一条「坏 JSON 输入」的错误处理测试确认能捕获。
- [ ] **M31** 为所有存量 JWT 签发方补 `exp` 声明（或过渡期显式 `requireExp: false`）。
  *验证*：签发一枚 token 用 `jwt.io` 等工具确认含 `exp`；
  用无 `exp` 的存量 token 调一次受保护的 RPC，预期 401（未改造前）。
- [ ] **M32** 清理 `PoolConfig` 配置里的未知 / 拼错键，核对取值区间与 `min <= max`。
  *验证*：`grep -rn "min_connections\|max_connections\|connect_timeout\|wait_timeout" config/ .env* deploy/`
  逐项对照[配置范围表](../modules/swoole/connection-pool.md#配置范围)；
  启动应用确认不再抛 `Unknown pool option` / `Invalid value for`。
- [ ] **M33** 排查多实现同接口的 `#[Component]`，用 `#[Component(value: ...)]` 消歧。
  *验证*：`grep -rln "#\[Component" src/ | xargs grep -l "implements "` 粗筛后逐个确认；
  启动后调用一次每个接口的注入点，确认不再抛 `Ambiguous components for interface`。
- [ ] **M34** 「删分组键 = 清整组」的用法改为 `$driver->clear($key)`（PSR-16 / 池层
  `deleteItem()` 已是精确删除）。
  *验证*：`grep -rn "deleteItem('group\.\|deleteItem(\"group\." src/` 逐处复核；
  升级后验证一次「删组」场景：组内其它键预期**仍然命中**。
- [ ] **M35** `catch (\PDOException)` 处理约束冲突 / 死锁的代码改为 catch
  `DataIntegrityViolationException` / `DeadlockException`。
  *验证*：`grep -rn "catch (\\\\PDOException" src/` 逐处复核；
  补一条「唯一键冲突」集成测试确认能捕获 `DataIntegrityViolationException`。
- [ ] **M36** 确认文件缓存目录（含 metadata 目录）归运行账号所有且不是软链；
  需要共享缓存的场景改用 Redis 驱动。
  *验证*：`ls -ld` 缓存目录确认属主与无 `l` 权限位；用运行账号启动应用，
  确认不再抛 `缓存目录不能是符号链接` / `不属于当前用户`。
- [ ] **M37** 缓存配置里的 `serialized` 键改为 `serialize`。
  *验证*：`grep -rn "'serialized'\|\"serialized\"\|serialized =>" config/ src/` 应无输出；
  启动应用确认不再抛 `Unknown Ephemeral option: "serialized"`。
- [ ] **M38** 核对可信代理链的实际层数：多于一层时把
  `application.web.trusted_proxy_hops` 调大（默认 `1`）；收到宽私网网段启动告警时
  收窄 `application.web.trusted_proxies`。
  *验证*：`grep -rn "WEB_TRUSTED_PROXY_HOPS\|WEB_TRUSTED_PROXIES" .env* deploy/`；
  启动应用确认日志里没有「覆盖大段私网」告警；
  用 `curl -H 'X-Forwarded-For: 1.1.1.1, 2.2.2.2'` 验证限流键取到的是
  剥离后剩余的地址而非伪造值。
- [ ] **M43** 依赖旧默认端口 `8080` 的 RPC 客户端显式配置端口
  （`application.rpc.default.port: 8080` 或 `RPC_{NS}_{SERVICE}__PORT=8080`）；
  未配置 host 的客户端核对 ns 与 k8s headless Service 同名（升级后按 ns 寻址）。
  *验证*：`grep -rn "RPC_DEFAULT\|__PORT" .env* deploy/` 对照复核；
  升级后对每个 RPC 客户端发一次真实调用，确认请求到达预期主机
  （访问日志 / 抓包看 Host），不再出现「连不上 localhost:8080」。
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
- [ ] 用 swoole 模式部署的服务：确认 `POST /rpc` 可达（v0.9 系列的已知缺陷——
  worker 重建时绕过入口 handler，修复随 v0.9.4 正式版合入（`b593263c`），详见
  [RPC 服务端文档](/modules/rpc/server#swoole-rpc-404)）。
- [ ] 复核 `kuiper\otel\Telemetry` 上已废弃的 5 个方法（deprecated 门面与 SDK API
  的逐条对照见 [otel 配置指南](/modules/otel/configuration#telemetry-门面方法迁移对照-deprecated)）、
  `ComponentTrait`、`Connection::isRetryableError()` 的调用点。

### 4.3 正式发布前的验证建议

- [ ] 用 `COMPONENT_SCAN_CACHE_TYPE=file` 跑一次冷 / 热两次启动，确认组件扫描缓存路径正常。
- [ ] 跑完 `vendor/bin/phpunit --testsuite unit` 与 `--testsuite integration`。
- [ ] 跑 `vendor/bin/phpstan analyse` 确认 0 error。
- [ ] 在预发环境验证：会话登录态、Redis 对象缓存、RPC 超时重试、Web 限流（可信代理场景）。
