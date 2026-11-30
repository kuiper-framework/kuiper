# 补测过程中发现的源码缺陷清单（2026-12-01）

> 来源：为发布文档补齐能力级测试时，由测试用例实测暴露的 `src/` 行为问题。
> **本次未修改任何 `src/` 代码**——这些是待决策项，不是已修复项。
> 每条都附了可复现的证据；标注「实测」的均已由测试断言固定。共 30 条（补测新增 527 个用例）。

## 一、db 包（6 条）

| # | 位置 | 问题 | 证据 |
|---|---|---|---|
| 1 | `db/src/Criteria.php:498-502` | **NOT 子句丢失绑定值**：And/Or 分支返回 `[sql, v1, v2…]`，NotClause 分支只取 `$stmt[1]`，其余绑定值被丢弃 | 实测 `not(where(a,1)->and(where(b,2)))` → SQL `!((a = ?) AND (b = ?))` 只有 **1** 个绑定值，占位符与绑定数不匹配，执行必错 |
| 2 | `db/src/metadata/MetaModel.php:261` | `getUniqueKey()` 默认 joiner 写成 `"\0x1"`（`chr(0).'x1'`），与接口 `MetaModelInterface.php:85` 声明的 `"\x01"` 不一致 | 十六进制实测 `007831` vs `01`；实现默认值生效，唯一键里会混入 `chr(0)` 与字面 `x1` |
| 3 | `db/src/metadata/MetaModelProperty.php:149-165` | `thaw()` 写内嵌对象列时，非空 typed property（`public Addr $address;`）未初始化 → `getValue()` 抛 `Error: Typed property must not be accessed before initialization` | 「自动 new 出内嵌实例」的分支永远走不到，只有 `?Addr $address = null` 才能正常 thaw |
| 4 | `db/src/converter/JoinerConverter.php:53` | `trim($dbData, $this->delimiter)` 第二参是**字符集**不是子串 | 分隔符 `::` 时 `':a'` 被 trim 成 `'a'`，读回变成 `['a']`，原始值 `:a` 丢失 |
| 5 | `db/src/metadata/MetaModelFactory.php:139-151` | `#[Convert('未注册的转换器')]` 时 `registry->get()` 返回 null，代码继续走「类型不支持」分支 | 抛 `Unsupported type string for ...`，掩盖了真正原因（转换器未注册），排障方向被带偏 |
| 6 | `db/src/criteria/MetaModelCriteriaFilter.php:96` | `if (false === $column)` 是死代码 | `current()` 对空数组返回 `null` 而非 `false`，且判断出现在 `current($columns)` 已被使用之后 |

## 二、web / http-client（5 条）

| # | 位置 | 问题 | 证据 |
|---|---|---|---|
| 7 | `web/src/AttributeProcessor.php:137-144` + `web/src/middleware/MiddlewareFactory.php:22-24` | **路由级中间件 priority 方向与接口注释相反**：代码按 priority 升序排序后依次 `$route->add()`，而 Slim 路由中间件栈是后进先出 → **数值大的先执行**；而接口注释写的是「the smaller one run first」 | 实测 `#[RateLimit]`(512) 先于 `#[LoginOnly]`(101) 执行。对比 `WebConfiguration.php:254-264` 处理应用级中间件时用 `ksort`+`array_reverse` 显式补偿了 LIFO，**路由级漏了同样的补偿** |
| 8 | `web/src/AttributeProcessor.php:114` | ① 异常消息里插值的是 ReflectionClass **对象**（`$reflectionMethod->getDeclaringClass()`），文本变成整段反射 dump；② 异常在第一个 pattern 的路由**已注册之后**抛出，残留 1 条路由；③ 第 75 行 `$this->processed = true` 因异常未执行，再次 `process()` 会重复注册 | 实测路由数 1 → 2；应取 `getName()` |
| 9 | `web/src/AttributeProcessor.php:131` | 类级中间件用 `$method->getDeclaringClass()` 取，继承来的方法只拿到**父类**的类级中间件，子类自己的类级中间件不生效 | 实测子类 `#[RecAttr]` 对继承方法的 trace 为空；而类级前缀（第 58-62 行）取的是**子类**本身，同样作用于继承方法——两者行为不一致 |
| 10 | `http-client/src/HttpRpcExecutorFactory.php:135-159` | header 占位符替换先于路径执行，且替换后 `unset($parameters[$name])` | 同一参数同时用于 header 与 path 时，header 先消费掉参数，路径替换随即抛 `InvalidArgumentException: Method X::? has no parameter $id` |
| 11 | `http-client/src/HttpRpcExecutorFactory.php:138` | 异常消息里方法名被写死为 `'?'` | `sprintf('Method %s::%s has no parameter $%s', $this->interfaceClass, '?', $name)`，应为 `$method->getName()` |

## 三、cache / otel（7 条）

| # | 位置 | 问题 | 证据 |
|---|---|---|---|
| 12 | `cache/src/stash/driver/RedisDriver.php:139-150` | docblock 注释称 `makeKeyString('simple') → md5('cache:::simple')`，实际返回 `prefix.md5($nodeList[0])`，而 `$nodeList[0]` 已是 `md5('simple')` → 实为 `md5(md5('simple'))` | 既不含 `cache:::`，也不含后续分段 |
| 13 | `cache/src/stash/driver/RedisDriver.php:149-151` | **多段路径键与同首段键碰撞**：非 group 键只取第一段，`a/b` 与 `a` 落到同一个 Redis 键，互相覆盖 | 已在 `RedisDriverTest` 中固定该行为 |
| 14 | `cache/src/stash/driver/RedisDriver.php:92-95` | `clear(null)` 直接 `return true`，不做任何清理 | PSR-6 的 `clear()` 应清空整个池；Ephemeral/FileDriver 会真清，RedisDriver 下等同空操作 |
| 15 | `cache/src/stash/driver/RedisDriver.php:81-83` | `storeData()` 在 `$ttl < 1` 时返回 `true` 却**不写入** | 调用方误以为写成功 |
| 16 | `cache/src/stash/driver/RedisDriver.php:149-150` | 空键 `''` 时 `$nodeList[0]` 未定义 → PHP warning + `md5(null)` deprecation | 键合法性未校验 |
| 17 | `rpc/src/otel/TraceRpcClient.php:129-134` vs `rpc/src/otel/TraceRpcServer.php:130-138` | 两端 `shortClassName` 实现不一致：Server 版按 `\` 再按 `.` 截断，Client 版只按 `\` 截断 | 点号分隔的服务名下，客户端 span 名 `winwin.ip.IpServant/query`、服务端 `IpServant/query`，**两端 span 名不一致**（Server 版注释明确要求「统一取末段」） |
| 18 | `otel/src/OtlpExporterFactory.php:74-89` | endpoint 显式带路径时，metrics 也沿用该路径（`/v1/traces`），不会补 `/v1/metrics` | 实测确认 |

## 四、event / console / runtime（9 条）

| # | 位置 | 问题 | 证据 |
|---|---|---|---|
| 19 | `event/src/StoppableEventTrait.php:14-38` | trait 只提供 `stopPropagation()`/`isPropagationStopped()`；使用方若不同时 `implements Psr\EventDispatcher\StoppableEventInterface`，Symfony 的 `callListeners()`（只认 PSR 接口）**不会中断传播** | trait 等于无效 |
| 20 | `event/src/EventConfiguration.php:98-99` + `event/src/EventDispatcher.php:28-31` | `application.listeners` / `bootstrap_listeners` 用 **map 形式**（`'custom.event' => ClassName`）配的自定义事件名虽注册成功，但 `EventDispatcher::dispatch()` 不转发 eventName（Symfony 回落 `get_class($event)`） | 该监听器**永远不会被触发**（实测：直接委托 Symfony dispatcher 显式传 eventName 可触发，kuiper 包装层不行） |
| 21 | `event/src/EventConfiguration.php:86-102` | 三个注册分支都不命中时**静默丢弃** | 无 else、无日志、无异常 |
| 22 | `event/src/EventConfiguration.php:109-118` | `bootstrap_listeners` 与 `listeners` 两段代码逐字相同，语义无差别 | 疑似历史遗留 |
| 23 | `console/src/ConsoleApplicationConfiguration.php:64-70` | `#[Command]` 不带名字时 `setName('')` 抛 `InvalidArgumentException: Command name "" is invalid`，**异常信息里没有类名** | 无法定位是哪个命令 |
| 24 | `console/src/ConsoleApplicationConfiguration.php:44-53` | `application.commands` 的键必须与命令自身 `getName()` 一致，kuiper 侧既不校验也不提示 | 配置写错要到运行时才暴露（`CommandNotFoundException`） |
| 25 | `runtime/src/Runtime.php:103-107` | `SERVER_MODE=frankenphp` 时先 `createServerRequestCreator()`（要求容器里有 PSR-17 工厂）**再**检查 `frankenphp_handle_request` | 判定顺序反了：环境不对时用户先看到「PSR-17 factories are not available」而不是「不在 FrankenPHP worker 模式」 |
| 26 | `runtime/src/AutoConfigurationLoader.php:62` | 用 `getenv()` 而非框架统一的 `kuiper\helper\env()` | 写在 `.env` 里的 `AUTO_CONFIGURATION_ENABLED=false`（只进 `$_ENV`/`$_SERVER`）**不生效**（`docs/reviews/audit-undocumented.md` 已记录） |
| 27 | `runtime/src/AutoConfigurationLoader.php:73-83 / 249-254` | 缓存文件非原子写入且直接 `include` | 并发冷启动可能读到半截文件导致 Parse Error，无降级路径（同上 audit 已记录） |

## 五、rpc / swoole（3 条）

| # | 位置 | 问题 | 证据 |
|---|---|---|---|
| 28 | `rpc/src/transporter/SwooleTcpTransporter.php:42`、`SwooleCoroutineTcpTransporter.php:42` | **Swoole 6.x 上 `send()` 必然崩溃**：`new \Swoole\Coroutine\Socket($host, $port, $timeout)` 是 Swoole ≤5 的构造签名；Swoole ≥6（本机 6.2.3，composer 已依赖 `swoole/ide-helper: ^6.0`）改为 `__construct(int $domain, int $type, int $protocol)` + 显式 `connect()` | 实测 `send()` 100% 抛 `TypeError: Argument #1 ($domain) must be of type int, string given`，只有 `sendDirect()` 可用。附带：两个类除类名外**逐字节相同**（纯复制粘贴） |
| 29 | `rpc/src/message/RpcRequest.php:77` | **`withAttribute()` 无法覆盖已有属性**：`$this->attributes + [$name => $value]` 用数组 union（左操作数键值优先），实测 `withAttribute('a', 2)` 在已有 `a=1` 时仍返回 1 | 与 `with*` 的不可变替换语义不符；影响 `NamespaceAsHost`（预置的 `rpc.host` 不会被替换）。现有调用方恰好都「先读后写」未触发线上问题 |
| 30 | `swoole/src/pool/PoolStatisticsTrait.php:148` + `PrometheusMetricsExporter.php:49` | `waiting_coroutines` 键被注释掉，而导出器读 `$stats['waiting_coroutines'] ?? 0` → `connection_pool_waiting_coroutines` 指标恒为 0 | trait 内 `getWaitingCoroutines()` 本身也恒返 0（源码有注释，属半已知问题） |

## 六、覆盖与建议优先级

| 优先级 | 条目 | 理由 |
|---|---|---|
| **高** | #1（绑定值丢失）、#7（priority 方向）、#13（键碰撞）、#28（Swoole 6 上 TCP send 必崩） | 直接导致查询报错 / 执行顺序与文档相反 / 数据互相覆盖 / 传输器不可用 |
| **中** | #2、#3、#10、#14、#15、#16、#17、#20、#25、#26、#29 | 功能或数据正确性受影响，但有绕行方式 |
| **低** | #4–#6、#8、#9、#11、#12、#18、#19、#21–#24、#27、#30 | 报错信息、可观测性、文档注释与死代码清理 |

其中 #19、#26、#27 已在 `docs/reviews/audit-undocumented.md` 有历史记录，属未闭环项。
