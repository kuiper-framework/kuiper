# rpc / resilience / swoole 模块审核报告

> 审核基线：kuiper-v9 分支 `v0.9`（commit `9758e2e08f9e27bbfa95594533a33355a8b5a7da`）
> 审核范围：docs/modules/{rpc,resilience,swoole}/*.md（共 22 篇）↔ src/{rpc,resilience,swoole}/**、tests/{rpc,resilience,swoole}/**、tests/integration/swoole/**
> 审核人：Orca worker（agent claude）  日期：2026-11-29
> **快照说明**：本报告为 2026-11-29 的只读审核快照，正文中的测试数量、文件数、行号引用均为当时的实测值。仓库迁入 monorepo 布局后，代码路径统一为 `<包>/src/…`、`<包>/tests/…`（本文已批量改写）。当前实际全量测试为 2701 tests / 7372 assertions，与正文记录的数字有出入属正常。

## 一、结论速览

| 模块 | 文档数 | 代码文件 | 测试文件 | 文档一致性 | 示例正确性 | 测试覆盖 | Clean Code | 设计 | blocker | major | minor | nit |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| rpc | 12 | 110 | 62 | 7 处偏差 | 2 处错误 | 4 处缺口 | 3 | 3 | 1 | 5 | 9 | 3 |
| resilience | 5 | 77 | 6 | 2 处偏差 | 0 错误 | 3 处缺口 | 1 | 2 | 0 | 1 | 3 | 1 |
| swoole | 5 | 38 | 32 | 4 处偏差 | 2 处错误 | 3 处缺口 | 2 | 1 | 1 | 3 | 4 | 2 |
| 合计 | 22 | 225 | 100 | — | — | — | — | — | **2** | **9** | **16** | **6** |

> 跨模块问题（如协程测试基建、服务发现缓存 key）在计数时归入主要受影响模块，不重复计。

**实测验证结果汇总**（详见「五、实际执行过的验证」）：

- 非协程全量测试：`tests/rpc + tests/resilience + tests/swoole` 578 个测试全部通过（20 skip）。
- 协程模式测试（`tests/run-with-coroutine.php`）：`tests/integration/swoole` 77 个测试中 **1 个失败**（aged_timeout 默认值）、42 个被跳过；跑全量会因 `CoroutineTest.php` 嵌套 `Coroutine\run` **Fatal**。
- 文档 PHP 示例 185 个代码块 `php -l`：**183 通过，2 个语法错误**。
- 关键示例实际执行：4 组通过、1 组失败（client.md 手动组装 TCP 客户端）。
- `vendor/bin/phpstan analyse`（仓库配置 level 9）：**0 错误**；`php-cs-fixer --dry-run`：三模块 **0 问题**。

## 二、按维度的问题清单

### 2.1 文档 ↔ 代码一致性

#### [blocker] swoole 文档示例存在 PHP 语法错误（2 处）
- 文档：docs/modules/swoole/index.md:190、docs/modules/swoole/testing.md:554、docs/modules/swoole/testing.md:875
- 事实：`new \Swoole\Coroutine Channel(2)` 少了尾反斜杠，应为 `new \Swoole\Coroutine\Channel(2)` 或 `new Channel(2)`。`php -l` 实测报 `Parse error: syntax error, unexpected identifier "Channel"`。
- 影响：照抄直接 Parse error，页面无法运行。
- 建议：统一改为 `new \Swoole\Coroutine\Channel(...)` 并把文档示例纳入语法检查（仓库已有 `tests/Documentation/` 先例，swoole/rpc/resilience 尚未接入）。

#### [major] client.md / middleware.md「客户端默认不加载中间件、默认不启用服务发现」与实现相反
- 文档：docs/modules/rpc/client.md:326、client.md:333-334、client.md:335-336（§9/§10）、docs/modules/rpc/middleware.md:356-359（§7 前两条）
- 代码：rpc/src/RpcClientConfiguration.php:224-241（`resolveMiddlewares()` 读取 `application.rpc.*.middlewares`）、252-272（`service_discovery.enabled` 自动把 `ServiceDiscovery` 挂链首）
- 测试：rpc/tests/RpcClientConfigurationTest.php:264（`testServiceDiscoveryMiddlewareAddedWhenEnabled`）
- 事实：文档两处说「生成的代理默认使用空数组 / 需手动构造 `RpcExecutorFactory`」，但实现按配置解析中间件并自动挂服务发现；index.md:217 与 service-discovery.md §4 描述的才是正确行为，同一组文档内部互相矛盾。
- 影响：读者按 client.md 的说法手动组装重复代码，或误以为配置 `middlewares` 无效。
- 建议：更新 client.md §9/§10 与 middleware.md §7，与 index.md、service-discovery.md 保持一致。

#### [major] client.md 报文格式表把 `jsonrpc` 标成默认值，实际生效默认是 `tars`
- 文档：docs/modules/rpc/client.md:210（`| jsonrpc（默认） | 严格 JSON-RPC 2.0 …`）
- 代码：rpc/src/RpcClientConfiguration.php:57-58（`'serialization' => 'tars'` 默认）+ 362-373（`resolveSerialization()`：attribute 为 tars 时用 attribute，否则配置里是 tars 就用 tars）
- 事实：attribute 默认 `'jsonrpc'`，但配置默认 `'tars'`，两者合并后**生效默认是 tars**（`TarsHttpJsonRpcCodec`）。同文档 :36 已写明「`application.rpc` 里的配置（默认 `tars`）」，此处表格自相矛盾；configuration.md:61 与 best-practices.md:27 均正确写为 tars。
- 影响：对默认协议的理解直接影响与 v0.8 / 标准 JSON-RPC 服务端的互通排查。
- 建议：改为 `tars`（默认）。

#### [major] best-practices.md 声明的 serialization 优先级与实现不符
- 文档：docs/modules/rpc/best-practices.md:174「优先级：接口上 `#[RpcClient(serialization: ...)]` > 配置里的 `serialization` > 环境变量 `RPC_{NS}_{SERVICE}__SERIALIZATION`」
- 代码：rpc/src/RpcClientConfiguration.php:362-373
- 事实：
  1. 环境变量在同一层合并里**覆盖配置**（`array_merge(default, serviceConfig, attributeOptions, envOptions)`，:144-149），不是最低优先级——与 best-practices.md §1（:9-16）自己给出的「env 最高」表格矛盾；
  2. attribute 只有在填了 `tars` 时才优先（`isTarsSerialization` 判断），attribute 是默认 `jsonrpc` 时配置/环境变量可覆盖它。
  - 具体反例：`#[RpcClient(serialization: 'jsonrpc')]` 显式声明 + `RPC_X_Y__SERIALIZATION=tars`，实际发送 TARS 报文，而按文档 §5 应为 jsonrpc。
- 建议：把 §5 的优先级描述改写为「attribute 填 tars 时强制 tars；否则取 env > services > default 合并后的 serialization」。

#### [major] server.md / middleware.md「业务异常会穿过服务端中间件」与实现不符（实测）
- 文档：docs/modules/rpc/server.md:312「业务异常会穿过中间件，可被服务端中间件捕获/上报」、docs/modules/rpc/middleware.md:215 同句
- 代码：rpc/src/server/RpcServerRpcRequestHandler.php:115-121 —— `serve()` 内 `catch (\Throwable)` 把业务异常就地转成 `-32603` 错误响应；中间件包裹的正是 `serve()`（:56、:68-73），因此收不到异常。
- 实测：注册一个抛 `RuntimeException` 的服务 + 记录型中间件，响应为错误 JSON，中间件 `seen` 为空（「业务异常未穿过中间件」）。
- 影响：按文档写的上报/审计中间件对业务异常永远不会触发；内置 `Error` 中间件在默认装配下也只对中间件自身抛出的异常生效。
- 建议：要么改文档，要么把异常转换从 `serve()` 上移到中间件链外层（与 `Error` 中间件的定位对齐）。

#### [major] 业务异常的 message 与序列化异常信息直接返回给远程调用方
- 代码：rpc/src/server/RpcServerRpcRequestHandler.php:119-121（`errorResponse(..., $e->getMessage(), $e)`）、rpc/src/codec/TarsHttpJsonRpcCodec.php:137-145（`error.data` 为 base64 的 `class/message/code`）
- 实测响应：`{"error":{"code":-32603,"message":"business boom","data":"eyJjbGFzcyI6…"}}`，data 解码后含异常类名与完整消息。
- 影响：默认配置下内部异常细节（可能含 SQL、文件路径）会通过 RPC 暴露给外部客户端；同时这是上一条「Error 中间件无效」的根源。
- 建议：默认对外隐藏 message/data（或仅对 `JsonRpcServerException` 透传），内部细节进日志。

#### [major] `aged_timeout` 默认值文档写 `-1`，代码为 `300`，且文档验证测试实测失败
- 文档：docs/modules/swoole/connection-pool.md:51 与 :71（`默认: -1，不启用`）、:129 配置范围表；docs/modules/rpc/connection-pool.md:39、:51
- 代码：swoole/src/pool/PoolConfig.php:72-77（默认 300，注释明确「默认 300s」）
- 测试：tests/integration/swoole/coroutine_enabled/ConnectionPoolTest.php:361 断言 `-1` → 协程模式实测 `Failed asserting that 300.0 matches expected -1`；而 swoole/tests/pool/PoolConfigTest.php:31 已断言 300——两个测试对同一默认值各执一词。
- 影响：按文档假设「连接永不过期」的部署，长驻 worker 下的连接会被默认 300s 替换（这通常反而是对的行为，但与文档相反）。
- 建议：文档改为 300 并说明动机（防复用被服务端断开的连接）；同步修正 `coroutine_enabled/ConnectionPoolTest`。

#### [major] resilience/configuration.md「重试实例协程并发会互相污染」已过时，与 retry.md 矛盾
- 文档：docs/modules/resilience/configuration.md:96-97「`RetryImpl` 有实例内重试计数，协程并发复用同一实例会互相污染」
- 代码：resilience/src/retry/RetryImpl.php:81-82（每次 `decorate()` 新建 `RetryState`）、:33-35（类注释明确「同一 Retry 实例可以被并发调用（协程）复用而不互相干扰」）
- 对照：docs/modules/resilience/retry.md:133-134 写的是正确语义（3ba46ff 之后的行为）。
- 影响：configuration.md 未随 3ba46ff 同步更新，读者会做出不必要的「每协程新建实例」设计。
- 建议：删除该条，指向 retry.md 的「已知行为与限制」。

#### [major] swoole/testing.md 给出的协程测试运行方式不可用，仓库自带 runner 与协程测试互相冲突
- 文档：docs/modules/swoole/testing.md:830-835「`php -d swoole.enable_coroutine=on ./vendor/bin/phpunit tests/swoole`」
- 事实：
  1. `swoole.enable_coroutine` 不是让 PHPUnit 跑在协程里的开关；仓库实际入口是 tests/run-with-coroutine.php；
  2. 用该 runner 实测：`swoole/tests/CoroutineTest.php`（:145、:157、:172、:194 嵌套 `\Swoole\Coroutine\run`）与 `swoole/tests/concurrency/ConcurrencyFactoryTest.php`（:247）在协程内再次 `Coroutine\run` → `Fatal error: Swoole\Coroutine\Scheduler::start(): Unable to call Event::wait() in coroutine`，全量协程跑不完；runner 先 `Coroutine::enable()` 还导致 `CoroutineTest` 前 5 个「非协程」断言失败；
  3. 默认（非协程）跑法下，协程测试全部被 setUp 静默跳过：`tests/integration/swoole` 77 个测试 skip 36 个——文档验证测试实际长期不运行。
- 影响：swoole 文档示例的「安全网」（integration 测试）形同虚设，且 aged_timeout 回归已经漏网（上一条）。
- 建议：runner 里区分「需要非协程上下文」的用例（改为独立进程或 skip 标记），并在 CI 中显式跑协程批次。

#### [major] `ServiceDiscovery` 缓存 key 违反 PSR-16 保留字符规范
- 文档：docs/modules/rpc/service-discovery.md:186-200（「可以使用…任意 PSR-16 实现」「缓存 key 是 `namespace:name:version`」）
- 代码：rpc/src/client/middleware/ServiceDiscovery.php:67、:80（`$this->cache->set($key, …)`，key 即 `(string) ServiceLocator`）；rpc/src/message/ServiceLocatorImpl.php:47-50（格式 `ns:name:version`）
- 事实：PSR-16 规定 key 不得含 `{}()/\@:`，`:` 是保留字符。kuiper 自己的 `SimpleCache` 不校验所以能跑，但换成 Symfony Cache 等严格实现会抛 `InvalidArgumentException`。
- 建议：对 key 做 md5/替换处理后再写入缓存（文档与实现一起改）。

#### [minor] 服务端配置文档缺少 `path`、`MappedRequestHandler` 相关行为
- 文档：docs/modules/rpc/configuration.md:157-163（服务端配置项表无 `path`）；docs/modules/rpc/index.md:84-91 与 server.md:84-91（`RpcServerConfiguration` 注册清单缺 `MappedRequestHandler`）
- 代码：rpc/src/RpcServerConfiguration.php:62（`'path' => env('RPC_SERVER_PATH', '/rpc')`）、:79 与 :205-233（`createMappedRequestHandler`：按 `application.http.rpc_path` / `application.http.rpc_port` 分流网页与 RPC）
- 建议：补两行表格 + 一段「单端口同时提供网页与 /rpc」的说明（best-practices.md:180 已提到该行为但没有出处）。

#### [minor] codec.md §5「目前仅支持 jsonrpc」与其余内容矛盾
- 文档：docs/modules/rpc/codec.md:187-197（「目前仅支持 …serialization: jsonrpc」「`HttpJsonRpcCodec` 的 `supports()` 只在 protocol=http 且 serialization=jsonrpc」）
- 代码：rpc/src/codec/TarsHttpJsonRpcCodec.php:68-72（支持 `http/https` × `tars/jsonrpc`）、rpc/src/codec/HttpJsonRpcCodec.php:31-35（含 `https`）
- 建议：删除该节或改为「serialization 取值：tars / jsonrpc；HttpJsonRpcCodec 支持 http 与 https」。

#### [minor] client.md 错误表列出从未被抛出的 `TimedOutException`
- 文档：docs/modules/rpc/client.md:291
- 代码：全仓 `grep -rn "throw new.*TimedOutException"` 无结果（rpc/src/exception/TimedOutException.php 存在但零引用）；超时实际路径：Guzzle `CURLE_OPERATION_TIMEOUTED` → `ConnectException` → rpc/src/transporter/GuzzleHttpTransporter.php:72-73 → `ConnectionException`（best-practices.md:107 的描述是对的）。
- 建议：从错误表移除，或注明「当前实现不抛出」；`TimedOutException` 本身属死代码。

#### [minor] middleware.md 服务端 `AccessLog` 构造参数标为「无」
- 文档：docs/modules/rpc/middleware.md:225
- 代码：rpc/src/server/middleware/AccessLog.php:51-56（`?callable $requestFilter, float $sampleRate = 1.0`）
- 建议：更新表格（`AuthenticationMiddleware`/`RateLimitMiddleware`/`SensitiveDataMaskingMiddleware` 三行的参数列表与代码一致，已核对）。

#### [minor] `NamespaceAsHost` 文档描述的功能实际无人消费；best-practices 的说法与实现不符
- 文档：docs/modules/rpc/middleware.md:179-181（「写入 `rpc.host` 用于 host 路由扩展」）、docs/modules/rpc/best-practices.md:159（「以 namespace 作为 Host 头」）
- 代码：rpc/src/client/middleware/NamespaceAsHost.php:24-26（只写 attribute）；全仓 grep `rpc.host` 无读取方；`HttpJsonRpcCodec` 透传头仅 `traceparent/tracestate/baggage`（HttpJsonRpcCodec.php:29）
- 影响：该中间件当前是 no-op；「作为 Host 头」的说法不成立。
- 建议：要么实现消费端（codec 读取 `rpc.host` 换 Host 头），要么文档标注「预留、当前无效果」。

#### [minor] client.md 的 `#[RpcClient(protocol: ...)]` 写「保留但不再使用」
- 文档：docs/modules/rpc/client.md:38
- 代码：rpc/src/RpcClientConfiguration.php:474-477 —— attribute 的 `protocol` 仍会写入合并配置并参与校验（非 `http` 直接抛异常）。
- 建议：改为「仍参与配置合并，仅支持 http」。

#### [minor] rpc/connection-pool.md「`coroutineEnabled=true` 使用 DefaultConnectionPool（Swoole 协程）」表述不严谨
- 文档：docs/modules/rpc/connection-pool.md:64-65
- 代码：swoole/src/pool/PoolFactory.php:58-62 + swoole/src/pool/DefaultConnectionPool.php:54-58 —— 工厂的 `coroutineEnabled` 只决定池类型；`DefaultConnectionPool` 内部的通道与自动释放仍按**当时的 `Coroutine::isEnabled()`** 选择，非协程进程里 `PoolFactory(true)` 得到的是「SplQueueChannel + shutdown 释放」的池。
- 建议：补一句「true 仅在 Swoole 协程运行时创建/取用时才是协程语义」。

#### [minor] rpc/testing.md 引用不存在的测试路径
- 文档：docs/modules/rpc/testing.md:821 `./vendor/bin/phpunit swoole/tests/ConnectionPoolTest.php`
- 事实：该文件不存在；连接池文档验证测试位于 tests/integration/swoole/coroutine_enabled/ConnectionPoolTest.php 与 coroutine_disabled/。
- 建议：修正路径。

### 2.2 文档代码示例正确性

**统计**：22 篇文档共抽取 ```php 代码块 185 个，`php -l` 通过 183 个；对关键可执行示例另行实际运行（结果如下表）。

| 文档 | 代码块位置 | 状态 | 说明 |
|---|---|---|---|
| swoole/index.md | L190 | **发现问题（语法错误）** | `new \Swoole\Coroutine Channel(2)` Parse error，见 2.1 blocker |
| swoole/testing.md | L554、L875 | **发现问题（语法错误）** | 同上 |
| rpc/client.md | L311-322（§8 手动组装 TCP 客户端） | **发现问题（执行失败）** | 照抄运行报 `RuntimeException: No request codec found for protocol 'http'`。原因：`RpcExecutorFactory($handler, $middlewares)` 未传 `RpcRequestFactory`（带 tcp Endpoint），回退 factory 无 endpoint → `DefaultRpcRequestHandler.php:32` 把 protocol 判为 `http`，`TcpJsonRpcCodec::supports('http',…)` 为 false。同病：service-discovery.md:174、rpc/swoole-integration.md:124。正确写法：`new RpcExecutorFactory($handler, [], new RpcRequestFactory(new Serializer(), Endpoint::fromAddress('127.0.0.1:9000')), new Serializer())`（已实测修正后请求能到达传输器）。另 `(new ProxyGenerator($executorFactory))` 的构造参数被静默忽略（`ProxyGenerator` 无构造函数），应删去 |
| rpc/testing.md | L50-79（mock Guzzle 客户端） | 已执行验证通过 | 实测返回 `'Hello, Kuiper'`，验证了 `result[0]` 解包 |
| rpc/testing.md | L110-171（服务端三例） | 已执行验证通过 | `result` 数组、`-32601`、`-32602` 与文档一致 |
| resilience/circuitbreaker.md | L105-116（编程式配置） | 已执行验证通过 | builder 链式调用与默认值编译通过并可用 |
| resilience/retry.md | L77-87（编程式配置） | 已执行验证通过 | `RetryConfig::builder()` 默认即 exponential_backoff（RetryConfigBuilder.php:100），与文档 §7 表格一致 |
| rpc/middleware.md | L106-111（`new Retry(maxAttempts:…)`） | 已执行验证通过 | 命名参数与构造签名一致；`idempotentPatterns` 默认 `['*']` 与文档一致 |
| 其余 176 个代码块 | — | 静态检查通过（未执行） | 原因：依赖真实网络/数据库/容器/Swoole Server，或为片段示意；`php -l` 通过且类名/方法签名与源码逐一核对 |

**配置示例风格问题（minor，系统性）**：rpc/middleware.md:68-76、rpc/best-practices.md:34-54 与 :84-103、rpc/connection-pool.md:76-79、resilience/middleware.md:11-18 与 :61-65、resilience/circuitbreaker.md:72-82 与 :43-58 均用 YAML 展示配置。框架只支持 PHP 数组配置（`src/config.php`，src/ 无任何 YAML 加载），docs/guide/getting-started.md 等全部使用 PHP 数组写法。建议统一改为 PHP 数组，避免读者照抄 YAML。

### 2.3 测试覆盖

**现状**：`tests/rpc`（62 文件）、`tests/resilience`（6）、`tests/swoole + tests/integration/swoole`（32）。非协程全量 578 个测试通过。质量总体较好：`RpcClientConfigurationTest` 对 env 双前缀/连字符替换/attribute endpoint 优先级/443→https/超时缺省都有断言；`CircuitBreakerImplTest` + `StateTransitionTest` 与 3ba46ff 同步补充；`V08ClientCompatibilityTest`、`TarsClientIntegrationTest`、`TarsOutParamTest` 覆盖了 v0.8 互操作。

#### [major] 协程侧测试基建失效（与 2.1 的 runner 问题合并计一条）
- 默认跑法 36/77 个 integration 测试被静默跳过；协程 runner 与 `CoroutineTest`/`ConcurrencyFactoryTest` 冲突 Fatal，且 `testPoolConfigDefaults` 已经带着真实回归失败存活。
- 建议：见 2.1 对应条目。

#### [minor] StateStore 两个实现零测试
- `SwooleTableStateStore`（需要 Table 在协程前创建，可用与 DefaultConnectionPoolTest 相同的方式单测）与 `RedisStateStore`（可用 predis/fake 或 ext-redis 存在时才跑）均无任何测试；`getOpenAt` 的「状态非 OPEN 返回 0」分支（RedisStateStore.php:87、SwooleTableStateStore.php:84）是文档承诺行为（circuitbreaker.md:178-180 依赖它），未验证。

#### [minor] resilience 中间件包装层无测试
- `kuiper\resilience\middleware\{CircuitBreaker,Retry}`（resilience/src/middleware/）是 best-practices.md:160-162 推荐的生产用法，但 resilience/tests/ 下无对应测试；`Retry::process` 里 `!$result instanceof RpcResponseInterface` 的异常分支（Retry.php:56-58）完全未覆盖。

#### [minor] 熔断器慢调用率路径无测试
- `docs/modules/resilience/circuitbreaker.md:48-51` 承诺「慢调用率达到阈值即转 OPEN」；resilience/tests/ 下 grep "slow" 无结果，`SLOW_CALL_RATE_ABOVE_THRESHOLDS`、`CircuitBreakerOnSlowCallRateExceeded` 事件无任何测试触及。

#### [minor] rpc 客户端三个中间件无测试
- `NamespaceAsHost`、`AddRequestReferer`、client 侧 `AccessLog`（rpc/tests/client/middleware/ 只有 CircuitBreaker/NormalizeArguments/Retry/ServiceDiscovery）。其中 `NamespaceAsHost` 本身是 no-op（见 2.1），不测也罢但应先决断去留。

#### [minor] 其余缺口
- `PooledSession`（rpc/src/transporter/PooledSession.php）无测试（连接自动 release/discard 语义）；
- `SwooleTcpTransporter` / `SwooleCoroutineTcpTransporter` 无测试（可起本地 socket 做回环测试，SocketTcpTransporter 已有先例）；
- `RpcClientConfiguration` 对用户自定义 `middlewares` 类名的容器解析（含类名不可解析时的行为）无测试，仅测了 `ServiceDiscovery` 自动置顶；
- `getWaitingCoroutines()` 恒返 0（PoolStatisticsTrait.php:104-111）但文档把它当真实指标展示（swoole/connection-pool.md:401-402、index.md:36-37），既无测试断言也无文档说明。

**测试质量问题**：
- `tests/integration/swoole/coroutine_enabled/ConnectionPoolTest.php:361` 与 `swoole/tests/pool/PoolConfigTest.php:31` 对同一默认值断言相反（前者失败）——文档验证测试未随代码更新；
- `swoole/tests/pool/DefaultConnectionPoolEnhancedTest.php.bak` 备份文件被提交进仓库（nit，建议删除）。

### 2.4 Clean Code

- **静态检查实测**：`phpstan analyse`（仓库配置 level 9）0 错误；`php-cs-fixer --dry-run` 对 src/rpc、src/resilience、src/swoole 均 0 问题。用 `--level=max` 另跑出 16 个类型层面问题（如 `CircuitBreakerConfig.php:120` mixed→int、`SingleConnectionPool.php:76` mixed 拼接），属于超出仓库标准的可选改进，未计入下面的问题数。
- 文件规模全部 <800 行（最大 swoole/src/pool/DefaultConnectionPool.php 706 行）；未发现深层嵌套（>4 层）函数。
- 未发现裸吞异常：各处 catch 均有日志或 rethrow（如 DefaultConnectionPool.php:675-677）。

#### [minor] `RpcExecutor` 返回值反序列化逻辑重复约 40 行
- 位置：rpc/src/client/RpcExecutor.php:219-259（`denormalizeResult`）与 :178-217（`denormalizeValue`），仅开头 `isUnknown` 一行差异。
- 建议：`denormalizeResult` 复用 `denormalizeValue`。

#### [minor] 轻量版熔断/重试与 resilience 版长期并存，且自我标记为临时实现
- 位置：rpc/src/client/middleware/Retry.php:23-26、CircuitBreaker.php:21-24 均带 `@todo implement with kuiper/resilience …`；resilience 版已落地并被 best-practices.md:162 定位为「推荐」。两套实现行为不同（失败计数语义、异常分类），文档 middleware.md §3 与 resilience/middleware.md §4 各写一套。
- 建议：明确去留时间表；保留则去掉 `@todo` 并互相加 `@see`。

#### [minor] 用 `unset($this->connectionFactory)` 表示池已关闭
- 位置：swoole/src/pool/DefaultConnectionPool.php:104 与 :131-136（`ensurePoolOpen` 依赖 `isset`）；属性声明为非 readonly 的 `private $connectionFactory`（:36-38）。
- 建议：显式 `private bool $closed` 标志，语义更清晰。

#### [nit] client `Retry` 的注释说 exponential，实现是线性
- 位置：rpc/src/client/middleware/Retry.php:31（`exponential backoff: waitMs * attempt`）vs :55（`usleep($this->waitMs * 1000 * $attempt)`）。文档（middleware.md:114）写的是正确的「线性退避」，代码注释应同步。

#### [nit] 测试目录命名混乱
- rpc/tests/client/tests/fixtures/ 出现 `tests/tests` 嵌套；`swoole/tests/pool/DefaultConnectionPoolEnhancedTest.php.bak` 备份文件入库。

#### [nit] `PoolStatisticsTrait` 名不副实
- 该 trait 除统计外还承载连接注册表与协程占用关系（`$connections`/`$coroutineConnections`，PoolStatisticsTrait.php:35-54），是 `DefaultConnectionPool` 的核心状态而不仅是统计。建议改名 `PoolStateTrait` 或拆分。

### 2.5 设计审核

#### [major] 服务端错误边界把内部异常细节推给远程调用方（与 2.1 对应条目同源，设计视角）
- `serve()` 统一 `catch (\Throwable)` → `-32603 + $e->getMessage()` + TARS 下 base64 异常详情，导致：(a) 无法在中间件层做统一的脱敏/上报；(b) 内部信息外泄。这是默认行为而非可选项。
- 建议：引入可配置的 error presenter（默认只回码与通用文案），把「异常→响应」的转换点从 `serve()` 上移，同时让 `Error` 中间件回归有效。

#### [minor] `CircuitBreakerFactoryImpl` 硬编码时钟，Clock 可插拔承诺只兑现一半
- 位置：resilience/src/circuitbreaker/CircuitBreakerFactoryImpl.php:66（`$this->clock = new SimpleClock()`）；ResilienceConfiguration.php:83 装配的 `Clock` Bean 只流到了 StateStore 与 RetryFactoryImpl。
- 对照文档：resilience/index.md:17「可插拔时钟：等待与计时全部走 `Clock` 接口，Swoole 协程环境可替换为协程 sleep」——熔断器侧实际不可替换（configuration.md:98-100 只敢说「重试等待」）。
- 建议：给工厂构造函数加 `?Clock` 参数并 autowire。

#### [minor] `kuiper\rpc\middleware\{MiddlewareFactoryInterface, AbstractMiddlewareFactory}` 是无消费者的扩展点
- 全仓 grep：除自身定义外零引用（web 模块有自己的 `kuiper\web\middleware\AbstractMiddlewareFactory`，同名易混淆）；`getPriority()` 定义了优先级契约但没有任何装配逻辑消费它。
- 建议：删除或补上消费方（配置中间件按 priority 排序），并消除与 web 侧同名类的混淆。

#### [minor] `RpcClientConfiguration` 职责偏多
- 506 行内完成：配置合并、`services` 匹配、两代 env 前缀解析、endpoint/tls 解析、超时选项、中间件与服务发现装配、codec 选择、代理生成。任何一个环节（如 v0.8 env 兼容）独立成类都会更好测。现有测试只能反射私有属性（RpcClientConfigurationTest.php:327）侧面印证。

#### [nit] `SwooleCoroutineTcpTransporter` 与 `SwooleTcpTransporter` 代码 100% 重复
- 文档（transporters.md:116-117）已坦承；建议用继承或 `final class` 别名消除，避免修 bug 时只改一处。

## 三、值得肯定的做法

1. **文档「已知行为与限制」写得诚实准确**：resilience/circuitbreaker.md:171-180 的「多进程指标近似、状态恢复后 attempts 重置」与实现逐条对得上；rpc/middleware.md:143-152 对轻量熔断器失败计数不重置、协程串行化的自曝也很到位。
2. **TARS 兼容层设计**：`@extended` 回显、按名/按位置 out 参数双兼容、业务错误码回退 `-32603`（TarsHttpJsonRpcCodec.php:205-248），配合 `TarsOutParamTest`/`V08ClientCompatibilityTest` 形成了有真实互操作保障的边界。
3. **配置测试覆盖细**：`RpcClientConfigurationTest` 42 个用例把 env 两代前缀、`-`→`_`、attribute endpoint 与 env 的优先级、443→https、超时缺省都钉住了。
4. **连接池文档-测试联动的设计意图好**：`tests/integration/swoole` 用 `coroutine_enabled/coroutine_disabled` 两个目录显式声明运行环境诉求（虽然执行基建没跟上，见 major）。
5. **resilience 状态机**：`State::nextTransitions()` 集中声明转换表（State.php:55-64）+ `stateTransition()` 单点校验，配合 `MockClock` 让 OPEN→HALF_OPEN 可以无 sleep 测试。

## 四、待确认

1. **`docs/modules/rpc/best-practices.md:67-69` 的 minikube 实测数据**（kube-proxy DROP、30s 挂起、重试数分钟）无法在本环境复现（无 k8s 集群），未验证其准确性；与超时语义相关的结论（timeout → ConnectionException 可重试）已通过 Guzzle 源码核对（CurlFactory.php:1103-1106 `CURLE_OPERATION_TIMEOUTED ∈ connectionErrors`）。
2. **FrankenPHP 端到端**（rpc/testing.md §6、server.md §4）：本环境无 frankenphp 二进制，examples/Caddyfile 仅为静态核对。
3. **`AuthenticationMiddleware` 的 JWT HMAC 实现正确性**（HS256/384/512）只核对了构造签名与文档一致，未做密码学向量的实测；middleware.md:363-364「不支持 RS/ES」与代码一致。
4. **`JsonRpcHttpRequestHandler` 的 header 处理**：phpstan level-max 报 `flattenHeaders()` 返回类型瑕疵（JsonRpcHttpRequestHandler.php:123），属于仓库 level 9 标准之外的类型标注问题，是否要修由 owner 决定。

## 五、实际执行过的验证

| 命令 | 结果 |
|---|---|
| `./vendor/bin/phpunit --no-coverage tests/rpc tests/resilience tests/swoole` | 578 tests, 2728 assertions, OK（20 skipped：SwooleHelper「无 swoole」分支 9、Lock trylock 4、协程相关 7） |
| `./vendor/bin/phpunit --no-coverage tests/integration/swoole` | 77 tests OK（36 skipped——协程/非协程分组互跳） |
| `php tests/run-with-coroutine.php --no-coverage tests/integration/swoole` | 77 tests：**1 失败**（`testPoolConfigDefaults`：300 vs -1）、42 skipped |
| `php tests/run-with-coroutine.php --no-coverage tests/swoole`（及逐文件） | `CoroutineTest.php`、`ConcurrencyFactoryTest.php` → `Fatal error: Unable to call Event::wait() in coroutine`；其余文件通过 |
| `/tmp/audit/extract.php`（抽取 22 篇文档全部 ```php 块并 `php -l`） | 185 块中 183 OK、2 FAIL（swoole/index.md:190、swoole/testing.md:554/875） |
| `/tmp/audit/exec/proxy_demo.php`（client.md §8 示例原样执行） | `No request codec found for protocol 'http' and serialization 'jsonrpc'`（复现文档 bug） |
| `/tmp/audit/exec/proxy_fix.php`（补 `RpcRequestFactory`+endpoint 后） | 请求到达传输器，抛 `ConnectionException: Failed to connect…`（示例逻辑成立） |
| `/tmp/audit/exec/client_mock.php`（testing.md mock Guzzle + Retry 命名参数） | 返回 `'Hello, Kuiper'` ✓ |
| `/tmp/audit/exec/server_demo.php`（testing.md 服务端三例） | result 数组 / -32601 / -32602 与文档一致 ✓ |
| `/tmp/audit/exec/mw_demo.php`（服务端中间件异常穿透验证） | 业务异常未穿过中间件（server.md:312 / middleware.md:215 与实现不符） |
| `/tmp/audit/exec/resilience_demo.php`（circuitbreaker/retry 编程式配置示例） | 编译执行通过 ✓ |
| `./vendor/bin/phpstan analyse`（仓库配置） | `[OK] No errors` |
| `./vendor/bin/php-cs-fixer fix --dry-run` × src/{rpc,resilience,swoole} | 0 of 110 / 77 / 38 files |

所有临时脚本均在 /tmp/audit/ 下，未进入仓库。报告本身是本次唯一的新增文件。
