# 补测过程中发现的源码缺陷清单（2026-12-01）

> 来源：为发布文档补齐能力级测试时，由测试用例实测暴露的 `src/` 行为问题。
> **本清单建立时未修改任何 `src/` 代码**——这些是待决策项，不是已修复项。
> 每条都附了可复现的证据；标注「实测」的均已由测试断言固定。共 36 条（补测新增 606 个用例；其中 4 条高优先已修复）。

## 修复进展（2026-12-01）

以下 4 条高优先缺陷已修复，对应测试同步改为断言修复后的行为：

| # | 位置 | 修复内容 | 同步改动 |
|---|------|---------|---------|
| 1 | `db/src/Criteria.php` NotClause 分支 | 保留子句的**全部**绑定值 | `db/tests/CriteriaCompositionTest.php` |
| 7 | `web/src/AttributeProcessor.php` 路由级中间件 | priority 数值小的先执行（与 `MiddlewareFactory` 注释一致，与全局中间件方向统一） | `web/tests/routing/RouteMiddlewareAttachmentTest.php`、`docs/modules/web/middleware.md` |
| 13 | `cache/src/stash/driver/RedisDriver.php` 普通键映射 | 全部分段参与键名计算；单段键键名保持不变（已有缓存不失效） | `cache/tests/stash/driver/RedisDriverTest.php`、`docs/modules/cache/cache-drivers.md`、`docs/modules/cache/configuration.md`、`docs/modules/cache/index.md` |
| 28 | `rpc/src/transporter/SwooleTcpTransporter.php`、`SwooleCoroutineTcpTransporter.php` | 按 Swoole 版本分支建连：Swoole 6 用 `Socket(domain, type)` + `connect()`，Swoole 5 用旧签名 | `rpc/tests/transporter/SwooleTcpTransporterTest.php`（补 `send()` 路径）、`docs/modules/rpc/transporters.md` |

其余 26 条仍待决策。

## 一、db 包（6 条）

| # | 位置 | 问题 | 证据 |
|---|---|---|---|
| 1 | `db/src/Criteria.php:498-502` | **NOT 子句丢失绑定值**：And/Or 分支返回 `[sql, v1, v2…]`，NotClause 分支只取 `$stmt[1]`，其余绑定值被丢弃 | 实测 `not(where(a,1)->and(where(b,2)))` → SQL `!((a = ?) AND (b = ?))` 只有 **1** 个绑定值，占位符与绑定数不匹配，执行必错 |
| ~~2~~ | `db/src/metadata/MetaModel.php:261`（**已修**） | `getUniqueKey()` 默认 joiner 写成 `"\0x1"`（`chr(0).'x1'`），与接口 `MetaModelInterface.php:85` 声明的 `"\x01"` 不一致 | 十六进制实测 `007831` vs `01`；实现默认值生效，唯一键里会混入 `chr(0)` 与字面 `x1` |
| ~~3~~ | `db/src/metadata/MetaModelProperty.php:149-165`（**已修**） | `thaw()` 写内嵌对象列时，非空 typed property（`public Addr $address;`）未初始化 → `getValue()` 抛 `Error: Typed property must not be accessed before initialization` | 「自动 new 出内嵌实例」的分支永远走不到，只有 `?Addr $address = null` 才能正常 thaw |
| ~~4~~ | `db/src/converter/JoinerConverter.php:53`（**已修**） | `trim($dbData, $this->delimiter)` 第二参是**字符集**不是子串 | 分隔符 `::` 时 `':a'` 被 trim 成 `'a'`，读回变成 `['a']`，原始值 `:a` 丢失 |
| ~~5~~ | `db/src/metadata/MetaModelFactory.php:139-151`（**已修**） | `#[Convert('未注册的转换器')]` 时 `registry->get()` 返回 null，代码继续走「类型不支持」分支 | 抛 `Unsupported type string for ...`，掩盖了真正原因（转换器未注册），排障方向被带偏 |
| ~~6~~ | `db/src/criteria/MetaModelCriteriaFilter.php:96`（**已修**） | `if (false === $column)` 是死代码 | `current()` 对空数组返回 `null` 而非 `false`，且判断出现在 `current($columns)` 已被使用之后 |

## 二、web / http-client（5 条）

| # | 位置 | 问题 | 证据 |
|---|---|---|---|
| 7 | `web/src/AttributeProcessor.php:137-144` + `web/src/middleware/MiddlewareFactory.php:22-24` | **路由级中间件 priority 方向与接口注释相反**：代码按 priority 升序排序后依次 `$route->add()`，而 Slim 路由中间件栈是后进先出 → **数值大的先执行**；而接口注释写的是「the smaller one run first」 | 实测 `#[RateLimit]`(512) 先于 `#[LoginOnly]`(101) 执行。对比 `WebConfiguration.php:254-264` 处理应用级中间件时用 `ksort`+`array_reverse` 显式补偿了 LIFO，**路由级漏了同样的补偿** |
| ~~8~~ | `web/src/AttributeProcessor.php:114`（**已修**） | ① 异常消息里插值的是 ReflectionClass **对象**（`$reflectionMethod->getDeclaringClass()`），文本变成整段反射 dump；② 异常在第一个 pattern 的路由**已注册之后**抛出，残留 1 条路由；③ 第 75 行 `$this->processed = true` 因异常未执行，再次 `process()` 会重复注册 | 实测路由数 1 → 2；应取 `getName()` |
| ~~9~~ | `web/src/AttributeProcessor.php:131`（**已修**） | 类级中间件用 `$method->getDeclaringClass()` 取，继承来的方法只拿到**父类**的类级中间件，子类自己的类级中间件不生效 | 实测子类 `#[RecAttr]` 对继承方法的 trace 为空；而类级前缀（第 58-62 行）取的是**子类**本身，同样作用于继承方法——两者行为不一致 |
| ~~10~~ | `http-client/src/HttpRpcExecutorFactory.php:135-159`（**已修**） | header 占位符替换先于路径执行，且替换后 `unset($parameters[$name])` | 同一参数同时用于 header 与 path 时，header 先消费掉参数，路径替换随即抛 `InvalidArgumentException: Method X::? has no parameter $id` |
| ~~11~~ | `http-client/src/HttpRpcExecutorFactory.php:138`（**已修**） | 异常消息里方法名被写死为 `'?'` | `sprintf('Method %s::%s has no parameter $%s', $this->interfaceClass, '?', $name)`，应为 `$method->getName()` |

## 三、cache / otel（7 条）

| # | 位置 | 问题 | 证据 |
|---|---|---|---|
| ~~12~~ | `cache/src/stash/driver/RedisDriver.php:139-150`（**已修**） | docblock 注释称 `makeKeyString('simple') → md5('cache:::simple')`，实际返回 `prefix.md5($nodeList[0])`，而 `$nodeList[0]` 已是 `md5('simple')` → 实为 `md5(md5('simple'))` | 既不含 `cache:::`，也不含后续分段 |
| 13 | `cache/src/stash/driver/RedisDriver.php:149-151` | **多段路径键与同首段键碰撞**：非 group 键只取第一段，`a/b` 与 `a` 落到同一个 Redis 键，互相覆盖 | 已在 `RedisDriverTest` 中固定该行为 |
| ~~14~~ | `cache/src/stash/driver/RedisDriver.php:92-95`（**已修**） | `clear(null)` 直接 `return true`，不做任何清理 | PSR-6 的 `clear()` 应清空整个池；Ephemeral/FileDriver 会真清，RedisDriver 下等同空操作 |
| ~~15~~ | `cache/src/stash/driver/RedisDriver.php:81-83`（**已修**） | `storeData()` 在 `$ttl < 1` 时返回 `true` 却**不写入** | 调用方误以为写成功 |
| ~~16~~ | `cache/src/stash/driver/RedisDriver.php:149-150`（**已修**） | 空键 `''` 时 `$nodeList[0]` 未定义 → PHP warning + `md5(null)` deprecation | 键合法性未校验 |
| ~~17~~ | `rpc/src/otel/TraceRpcClient.php:129-134` vs `rpc/src/otel/TraceRpcServer.php:130-138`（**已修**） | 两端 `shortClassName` 实现不一致：Server 版按 `\` 再按 `.` 截断，Client 版只按 `\` 截断 | 点号分隔的服务名下，客户端 span 名 `winwin.ip.IpServant/query`、服务端 `IpServant/query`，**两端 span 名不一致**（Server 版注释明确要求「统一取末段」） |
| ~~18~~ | `otel/src/OtlpExporterFactory.php:74-89`（**已修**） | endpoint 显式带路径时，metrics 也沿用该路径（`/v1/traces`），不会补 `/v1/metrics` | 实测确认 |

## 四、event / console / runtime（9 条）

| # | 位置 | 问题 | 证据 |
|---|---|---|---|
| ~~19~~ | `event/src/StoppableEventTrait.php:14-38`（**已修**） | trait 只提供 `stopPropagation()`/`isPropagationStopped()`；使用方若不同时 `implements Psr\EventDispatcher\StoppableEventInterface`，Symfony 的 `callListeners()`（只认 PSR 接口）**不会中断传播** | trait 等于无效 |
| ~~20~~ | `event/src/EventConfiguration.php:98-99` + `event/src/EventDispatcher.php:28-31`（**已修**） | `application.listeners` / `bootstrap_listeners` 用 **map 形式**（`'custom.event' => ClassName`）配的自定义事件名虽注册成功，但 `EventDispatcher::dispatch()` 不转发 eventName（Symfony 回落 `get_class($event)`） | 该监听器**永远不会被触发**（实测：直接委托 Symfony dispatcher 显式传 eventName 可触发，kuiper 包装层不行） |
| ~~21~~ | `event/src/EventConfiguration.php:86-102`（**已修**） | 三个注册分支都不命中时**静默丢弃** | 无 else、无日志、无异常 |
| ~~22~~ | `event/src/EventConfiguration.php:109-118`（**已修**） | `bootstrap_listeners` 与 `listeners` 两段代码逐字相同，语义无差别 | 疑似历史遗留 |
| ~~23~~ | `console/src/ConsoleApplicationConfiguration.php:64-70`（**已修**） | `#[Command]` 不带名字时 `setName('')` 抛 `InvalidArgumentException: Command name "" is invalid`，**异常信息里没有类名** | 无法定位是哪个命令 |
| ~~24~~ | `console/src/ConsoleApplicationConfiguration.php:44-53`（**已修**） | `application.commands` 的键必须与命令自身 `getName()` 一致，kuiper 侧既不校验也不提示 | 配置写错要到运行时才暴露（`CommandNotFoundException`） |
| ~~25~~ | `runtime/src/Runtime.php:103-107`（**已修**） | `SERVER_MODE=frankenphp` 时先 `createServerRequestCreator()`（要求容器里有 PSR-17 工厂）**再**检查 `frankenphp_handle_request` | 判定顺序反了：环境不对时用户先看到「PSR-17 factories are not available」而不是「不在 FrankenPHP worker 模式」 |
| ~~26~~ | `runtime/src/AutoConfigurationLoader.php:62`（**已修**） | 用 `getenv()` 而非框架统一的 `kuiper\helper\env()` | 写在 `.env` 里的 `AUTO_CONFIGURATION_ENABLED=false`（只进 `$_ENV`/`$_SERVER`）**不生效**（`docs/reviews/audit-undocumented.md` 已记录） |
| ~~27~~ | `runtime/src/AutoConfigurationLoader.php:73-83 / 249-254`（**已修**） | 缓存文件非原子写入且直接 `include` | 并发冷启动可能读到半截文件导致 Parse Error，无降级路径（同上 audit 已记录） |

## 五、rpc / swoole（3 条）

| # | 位置 | 问题 | 证据 |
|---|---|---|---|
| 28 | `rpc/src/transporter/SwooleTcpTransporter.php:42`、`SwooleCoroutineTcpTransporter.php:42` | **Swoole 6.x 上 `send()` 必然崩溃**：`new \Swoole\Coroutine\Socket($host, $port, $timeout)` 是 Swoole ≤5 的构造签名；Swoole ≥6（本机 6.2.3，composer 已依赖 `swoole/ide-helper: ^6.0`）改为 `__construct(int $domain, int $type, int $protocol)` + 显式 `connect()` | 实测 `send()` 100% 抛 `TypeError: Argument #1 ($domain) must be of type int, string given`，只有 `sendDirect()` 可用。附带：两个类除类名外**逐字节相同**（纯复制粘贴） |
| ~~29~~ | `rpc/src/message/RpcRequest.php:77`（**已修**） | **`withAttribute()` 无法覆盖已有属性**：`$this->attributes + [$name => $value]` 用数组 union（左操作数键值优先），实测 `withAttribute('a', 2)` 在已有 `a=1` 时仍返回 1 | 与 `with*` 的不可变替换语义不符；影响 `NamespaceAsHost`（预置的 `rpc.host` 不会被替换）。现有调用方恰好都「先读后写」未触发线上问题 |
| ~~30~~ | `swoole/src/pool/PoolStatisticsTrait.php:148` + `PrometheusMetricsExporter.php:49`（**已修**） | `waiting_coroutines` 键被注释掉，而导出器读 `$stats['waiting_coroutines'] ?? 0` → `connection_pool_waiting_coroutines` 指标恒为 0 | trait 内 `getWaitingCoroutines()` 本身也恒返 0（源码有注释，属半已知问题） |

## 六、db（SQLite 真实 SQL 路径补测新增，6 条）

> 用 SQLite `:memory:` 跑真实 SQL 时暴露；前 4 条高优先缺陷修复后，这批用例可从 skip 改回真实断言。

| # | 位置 | 问题 | 复现 |
|---|---|---|---|
| ~~31~~ | `db/src/Statement.php:541-549`（高，**已修**） | 绑定值统一加 `:` 前缀，但 `where()/like()/in()/notIn()/orIn()/orNotIn()` 与数组条件 `addWhere()` 生成的 SQL 保留 `?` 占位符（Aura 不替换）→ PDO 无法把命名参数绑到问号占位符，**执行必然报错** | `from('users')->select('id')->where('status = ?', 1)->query()` → `SQLSTATE[HY000] (25) column index out of range`（MySQL 下为 HY093）。影响 AbstractCrudRepository 全部数组/Criteria 条件路径；命名占位符写法不受影响 |
| ~~32~~ | `db/src/Statement.php:191-209`（高，**已修**） | `where(string, ...$args)` 只取 `$args[0]` 作绑定，多标量绑定被丢弃；而 `Criteria::buildStatement()`（`Criteria.php:426-428`）正是以 `where(...getQuery())` 传 `[sql, v1, v2, …]` | `Criteria::create(['a'=>1,'b'=>2])->getQuery()` → `['(a = ?) AND (b = ?)', 1, 2]`；`$stmt->where(...$q)` 后 `getBindValues()` 实测只有 `[1]` |
| ~~33~~ | `db/src/AbstractCrudRepository.php:615-649`（高，**随 #31 的混用改写一并消除**） | `buildBatchUpdateStatement` 的 SET 用命名占位符 `:i1/:i2`，WHERE 经 `Statement::in()` 生成 `?`，同一 UPDATE 混用两类占位符 → HY093 执行必错 | 对同一实体表调 `batchUpdate([$a, $b])` 实测抛 `column index out of range` |
| ~~34~~ | `db/src/metadata/MetaModelFactory.php:198-210` + `db/src/DbConfiguration.php:134-140`（中）（**已修**） | DateTimeConverter 注册在 `\DateTimeInterface::class` 名下，但 `#[Convert]` 按参数类名查找 → 取到 null，随后抛误导性的 `MetaModelException: …is not annotated with Embeddable` | 实体属性标 `#[Convert(DateTimeConverter::class)]` 建模即抛错；`#[Convert(DateConverter::class)]`（注册在自身类名下）与 `?\DateTimeInterface` 类型声明（免标注）可用 |
| ~~35~~ | `db/src/sharding/Cluster.php:97-100`（低）（**已修**） | `getTableStrategy()` 未配置表时直接读数组键 → PHP warning + `TypeError: Return value must be of type StrategyInterface, null returned`；同文件 `createStatement()`（105 行）对同场景有清晰的 InvalidArgumentException，行为不一致 | `Cluster::getTableStrategy('unknown_table')` |
| ~~36~~ | `db/src/AbstractCrudRepository.php:47-57`（低）（**已修**） | 仅当 id 当前值为 `null` 才回填 lastInsertId；实体写成 `public int $id = 0` 时 0 被当作已赋值 → 显式插入 id=0 且不回填真实 id | `int $id = 0` + `#[GeneratedValue('AUTO')]` 的实体 insert 后 `$entity->id` 仍为 0，库里行 id 也是 0（实测） |

## 八、Symfony 7.1 兼容（3 条，**已修**）

> 起因：CI 矩阵（PHP 8.2 × Symfony 7.1.10/7.1.7）实测 3 个用例失败。诊断结论——
> **不是 7.0→7.1 的行为变化，而是两个 Symfony 新特性在 7.1 里尚不存在**：
> `InvokableCommand`（invokable 命令支持）自 **7.3** 起才有，
> `project_dir_var` 选项处理自 **7.4** 起才有。
> 修复方式是在 kuiper 侧补齐旧版本缺失的语义，且对新版保持幂等。

| # | 位置 | 问题 | 修复 |
|---|---|---|---|
| 37 | `console/src/ConsoleApplicationConfiguration.php` | Symfony ≤7.2 上「只实现 `__invoke()` 的命令」运行时抛 `LogicException: You must override the execute() method...`（`InvokableCommand` 是 7.3+ 才有的类） | 新增 `supportInvokableCommand()`：判定条件与 Symfony 7.3 构造器一致（可调用且 `execute()` 未被覆写），命中则 `setCode()` 挂上 `__invoke`；`class_exists(InvokableCommand::class)` 为真时直接返回，避免覆盖 7.3+ 基于 `#[Argument]`/`#[Option]` 的参数解析。三条命令注册路径统一调用 |
| 38 | 同上 | 默认命令分发走同一条 `run()` 路径，同样受 37 影响 | 同 37 的适配一并生效 |
| 39 | `runtime/src/Runtime.php` | Symfony <7.4 完全忽略 `project_dir_var` 选项，`$_SERVER['APP_PROJECT_DIR']` 始终为 null（构造器 docblock 早已声明该选项，只是没实现） | 父类构造**之前**补齐 7.4 的语义：`$_SERVER[$var] = $_ENV[$var] = $options['project_dir']`，`use_putenv` 时同步 `putenv`；`project_dir_var=false` 时跳过。与 7.4 原生路径同序、同值，7.4+ 重复赋值幂等 |

**验证**：Symfony 6.4.51/6.4.41 与 7.1.10/7.1.7 双版本下 `console/tests`+`runtime/tests` 与
全量套件均 0 失败；7.4.24（原生 invokable 路径）下 console/runtime 亦全绿。CI 的 7.1 列已转正。

> 版本串号勘误（2026-12-03 补注，历史结论不变）：上文「6.4.51」为当时文档笔误——`symfony/runtime`
> 6.4 线实际最高版本为 **v6.4.41**（packagist），6.4.51 不在该包中；实际验证用的是
> 6.4.41。修正见 [`compatibility.md`](../guide/compatibility.md#已知安全公告与不可用版本)。

> 补充：`symfony/console` 与 `symfony/runtime` 的 **7.0.x 在当前依赖树下无法安装**——
> `roave/security-advisories` 与 `symfony/runtime < 7.1.7` 冲突（安全公告阻断），composer 直接拒绝解析。
> 此前观察到的「7.0.8 全绿」来自更早的本地 vendor（早于该公告更新），不是一次全新解析的结果。
> 若要覆盖 7.0 线，需先处理 roave 约束或改用 6.4 列。

## 九、依赖收紧与安全公告（2026-12-01）

**收紧宽松约束**（root `composer.json` 的 require-dev）：
- `symfony/console: "*"` → `"^6.4 || ^7.0"`
- `symfony/serializer: "*"` → `"^6.4 || ^7.0"`
  理由：`*` 会解析到 7.4/8.x，而 kuiper 代码按 6.4~7.2 语义适配（见第八节）。
  CI 矩阵的 `--with` 约束也补上了 `symfony/serializer`，此前 6.4 列里它会解析到 7.4.25。

**补一个未声明的可选依赖**：`db/src/converter/ObjectConverter.php` 的构造器类型提示了
`Symfony\Component\Serializer\SerializerInterface`，但 `db/composer.json` 没有声明它
（该类无任何 Bean 注册/调用点，属「手动使用才需要」的可选转换器）。
已在 `db/composer.json` 的 `suggest` 中补上 `symfony/serializer`。

**安全公告提醒**（`composer audit`）：`symfony/runtime` 在 **6.4 与 7.1 均有 medium 级公告**
（CVE-2024-50340 及其补丁绕过 CVE-2026-46626 / CVE-2026-47767：Web 请求仍可设置
`APP_PROJECT_DIR`）。这源于 Symfony 自身的实现，不是 kuiper 引入——但第八节把 7.4 的
`project_dir_var` 语义回填到了 ≤7.3，等价于在旧版本上运行同一机制。
`symfony/serializer` 7.1.x 另有 medium 公告（CsvEncoder，仅影响 CSV 编码）。
建议：生产环境优先用 symfony/runtime ≥7.4（该特性原生可用且补丁更全），6.4 列保留为兼容性验证。

## 十、修复进展（2026-12-01 全部完成）

本清单 **36 条缺陷已全部修复**，分三批提交：

| 批次 | 提交 | 覆盖 |
|---|---|---|
| 高优先 4 条 | `aa466f22` | #1 db Criteria NOT 丢绑定值、#7 路由中间件 priority 方向、#13 RedisDriver 多段键碰撞、#28 Swoole 6 TCP send 必崩 |
| db 占位符 3 条 | `b95cc986` | #31 绑定值被强加 `:` 前缀、#32 `where()` 多标量被丢弃、#33 batchUpdate 混用两类占位符 |
| 中低优先 29 条 | 本次 | db 8 条、cache/otel/rpc/swoole/http-client 10 条、event/runtime/console/web 11 条 |

**修复过程中新发现并顺带修掉的同源问题**：
- `AbstractCrudRepository::batchInsert()` 的自增 id 回填整体错位（原来按 `lastInsertId, +1…` 填，实际是 `-N+1…`）；
- `MetaModelProperty::getValue()` 对未初始化 typed property 抛 Error（内嵌对象的父属性路径已做保护）。

**修复过程中新发现的后续修复**（同批完成）：
- `AbstractCrudRepository::update()`/`delete(entity)`/`deleteAll()`/`batchUpdate()` 对「主键未赋值」的实体改为抛明确异常（原会生成 `WHERE id = 0` 的全表更新）；原先「id 为 null 且配了 `#[NaturalId]` 时按自然键兜底」的隐式路径移除，请改用 `updateBy()`/`deleteBy()` 等 criteria 接口；
- `MetaModelProperty::getColumnValues()` 对内嵌对象的未初始化子属性按 null 处理（原直接 `getValue()` 抛 Error）；
- 键合法性校验统一到唯一规则源 `cache/src/stash/KeyValidator.php`：池层（`CacheItemPool::getItem/getItems/deleteItem/deleteItems`）与 `Ephemeral`/`FileDriver`/`RedisDriver` 一致，非法键抛同时实现 PSR-6/PSR-16 标记接口的 `kuiper\cache\stash\InvalidArgumentException`；批量方法先全量校验，不再「删一半」；
- 新增 `kuiper\event\NamedEventDispatcherInterface`（**PSR-14 接口零改动**，第三方实现者不受影响），提供类型安全的 `dispatchNamed(object, string)`，容器把同一实例暴露为该接口别名；
- `SERVER_MODE` 为空、由 `FRANKENPHP_WORKER` 自动识别的路径也前置到 `getRunner()` 阶段判定，不再拖到 run() 期。

**行为变更提示**（修复带来的语义调整，升级时需留意）：
- `RedisDriver::clear(null)` 由空操作改为按 prefix+md5 键形 SCAN 清理（共享 Redis 需配 namespace）；
- `RedisDriver` 空键/非法键改为抛 `Psr\Cache\InvalidArgumentException`；
- `RpcRequest::withAttribute()` 由「不覆盖」改为「覆盖」；
- `EventDispatcher` 的 map 形式监听器现在以配置键/attribute 上的事件名为准（原先由监听器自报）；
- `#[Command]`/`application.commands` 的配置错误改为**装配期即失败**；
- `bootstrap_listeners` 触发 `E_USER_DEPRECATED`（与 `listeners` 行为等价）。
