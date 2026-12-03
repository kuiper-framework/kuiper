# 无模块文档模块（db / http / runtime / event / helper / console）审核报告

> 审核基线：kuiper-v9 分支 `v0.9`（commit `9758e2e08f9e27bbfa95594533a33355a8b5a7da`，与 `v0.9` 分支同点）
> 审核范围：`src/{db,http,runtime,event,helper,console}/**` ↔ `tests/{db,http,runtime,event,helper,console}/**`（含跨模块文档偏差核查）
> 审核人：Orca worker（agent claude）　日期：2026-11-29
> **快照说明**：本报告为 2026-11-29 的只读审核快照，正文中的测试数量、文件数、行号引用均为当时的实测值。仓库迁入 monorepo 布局后，代码路径统一为 `<包>/src/…`、`<包>/tests/…`（本文已批量改写）。当前实际全量测试为 2701 tests / 7372 assertions，与正文记录的数字有出入属正常。
> 性质：只读审核，未修改任何 src/tests/docs 既有文件

## 一、结论速览

| 模块 | 文档数 | 代码文件 | 测试文件（测试方法数） | 文档一致性 | 示例正确性 | 测试覆盖 | Clean Code | 设计 | blocker | major | minor | nit |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| db | 0 | 109 | 2 (7) | 1 处重大偏差¹ | —（无本模块示例） | 1 处重大缺口 | 10 | 2 | 0 | 2 | 10 | 3 |
| http | 0 | 18 | 2 (5) | 0 | — | 1 处重大缺口 | 3 | 1 | 1 | 2 | 3 | 1 |
| runtime | 0 | 9 | 4 (18) | 1 处 minor 偏差¹ | 1 处 minor 偏差¹ | 1 处重大缺口 | 4 | 1 | 0 | 2 | 6 | 3 |
| event | 0 | 14 | 1 (2) | 0 | — | 1 处重大缺口 | 2 | 0 | 0 | 1 | 2 | 2 |
| helper | 0 | 10 | 6 (190) | 1 处重大偏差 | 1 处错误 | 1 处缺口 | 4 | 0 | 0 | 2 | 3 | 2 |
| console | 0 | 1 | 0 (0) | 0 | — | 1 处重大缺口 | 2 | 0 | 0 | 1 | 2 | 0 |
| 文档缺口（本组整体） | 0 | — | — | — | — | — | — | — | 0 | 1 | 0 | 0 |
| **合计** | **0** | **161** | **15 (222)** | — | — | — | — | — | **1** | **11** | **26** | **11** |

> ¹ 「无模块文档」本身就是本组最大的问题：文档一致性/示例维度里统计的是**其它模块文档与 concepts 文档引用这六个模块 API 时的偏差**（详见 2.1、2.2、2.6）。
> 全组合计：**blocker 1、major 11、minor 26、nit 11**（共 49 条）。数字以第二节逐条清单为准。

---

## 二、按维度的问题清单

### 2.1 文档 ↔ 代码一致性（含「代码存在但无文档」缺口）

六个模块都没有 `docs/modules/&lt;x&gt;/` 文档，因此本节从两个方向核查：(a) 其它文档对本组 API 的描述是否准确；(b) 缺文档的影响面评估。

#### [major] `docs/concepts/configuration.md` 的数据库环境变量与 `DbConfiguration` 实际读取的不一致
- 文档：docs/concepts/configuration.md:166-167（`'database' => env('DB_DATABASE')`、`'username' => env('DB_USERNAME')`）
- 代码：db/src/DbConfiguration.php:64-66 — 实际读取 `env('DB_NAME')`、`env('DB_USER')`、`env('DB_PASSWORD', env('DB_PASS'))`
- 事实：文档通篇（含 .env 示例 :218-221）写 `DB_DATABASE`/`DB_USERNAME`，代码不读这两个变量。按文档配置数据库，`application.database.name`、`user` 落到 null，连接时回落 `root`/`''`（DbConfiguration.php:116-117），表现为「连不上库/连到错误的库」，且无任何报错提示变量名不对
- 影响：使用者照文档做必然踩坑；db 又没有任何模块文档可以纠偏
- 建议：短期在 concepts 文档改成 `DB_NAME`/`DB_USER`；长期补 db 模块 configuration 文档（见 2.6）

#### [major] 全库文档大量使用 `env('X', 非字符串默认值)`，与 `env(): ?string` 签名冲突
- 文档：docs/concepts/configuration.md:87-89（`env('APP_DEBUG', false)`）、:165（`env('DB_PORT', 3306)`）、:247；docs/modules/web/index.md:107-110；docs/modules/web/error-handling.md:394,497,615；docs/modules/logger/configuration.md:58,64；docs/modules/logger/index.md:193
- 代码：helper/src/functions.php:16 — `function env(string $name, ?string $default = null): ?string`
- 事实（已执行验证）：
  - strict_types 调用方（仓库规范要求所有文件带 strict_types，examples/src/config.php:3 即如此）直接 `TypeError: Argument #2 ($default) must be of type ?string`
  - 弱类型调用方 `env('DB_PORT', 3306)` 返回字符串 `"3306"` 而非 int，与文档「类型转换」小节（configuration.md:243-248）宣称的行为不符
- 影响：照抄文档示例到符合规范的 config.php 会启动崩溃；弱类型下静默变成字符串，行为与文档描述不一致
- 建议：二选一——放宽 `env()` 签名为 `mixed` 默认值（返回值仍 string），或统一改写所有文档示例为 `env('X', '3306')` + 显式 cast。推荐后者（改动小、语义清晰）

#### [minor] `docs/modules/di/bean-definition.md` 的 `Connection` 构造示例与真实类签名冲突
- 文档：docs/modules/di/bean-definition.md:19-21 — `new Connection('localhost', 3306, 'user', 'pass')`
- 代码：db/src/Connection.php:78-85 — 真实签名是 `__construct(string $dsn, ?string $username, ?string $password, array $options = [], array $attributes = [])`
- 事实：示例未 import，但类名与框架内真实类 `kuiper\db\Connection` 同名；读者按此写 dsn 位会传成 `'localhost'`，连接必然失败
- 建议：示例改用非冲突名（如 `DbConnection`）或按真实签名书写

#### [minor] `docs/modules/rpc/swoole-integration.md` 的 `SWOOLE_LOG_LEVEL` 默认值与代码不符
- 文档：docs/modules/rpc/swoole-integration.md:146 — 默认值 `1`
- 代码：runtime/src/SwooleHttpRunner.php:66 — `(int) env('SWOOLE_LOG_LEVEL', '4')`，默认 4
- 影响：按文档预期日志级别与实际不符（4=INFO、1=ERROR 方向相反），排障时不易察觉

#### [major]（计入「文档缺口（本组整体）」行）六个模块的配置键、环境变量与核心契约没有任何规范文档
- db 的 `application.database.*` 配置键、`DB_*` 环境变量、`db/event/*` 事件；http 的 `application.http_client.*` 配置与 `HTTP_CLIENT_*` 环境变量；runtime 的 `SERVER_MODE`/`SWOOLE_*`/`FRANKENPHP_*`/`AUTO_CONFIGURATION_ENABLED`/`COMPONENT_SCAN_CACHE_*`；event 的 `application.listeners`/`application.bootstrap_listeners`；helper 的 `env()`/`ConfigInterface` 语义——全部无文档
- 证据：`ls docs/modules/` 仅含 cache, di, logger, otel, reflection, resilience, rpc, serializer, swoole, web；全库 grep 未见上述键名的系统说明（仅 otel/rpc 文档零散引用）
- 影响面按优先级排序与建议大纲见 2.6 节

#### （已核对无偏差的跨模块描述，供 owner 参考）
- docs/modules/otel/index.md:178-187 请求生命周期事件表：`RequestStarted`/`RequestFinished` 的字段（request/runtime/response/exception/duration/`isFailed()`）与 runtime/src/event/*.php 完全一致；三种 runtime（Psr15Runner/SwooleHttpRunner/FrankenPhpWorkerRunner）都会分发，与实现一致
- docs/modules/otel/configuration.md 环境变量表（OTEL_* 共 16 项）与 otel/src/OtelConfiguration.php:47-74 逐项一致（含 `OTEL_ENABLED` 默认 false、endpoint 默认 `http://127.0.0.1:4318`）
- docs/guide/migration-v0.9.md：`SERVER_PORT`→`SWOOLE_PORT`（:103）与 SwooleHttpRunner.php:55-56 一致；`AbstractCrudRepository` 构造签名（:78）与 AbstractCrudRepository.php:30-34 一致；`MetaModelFactory::getEntityClass()` 抛 `MetaModelException`（:81-82）与 MetaModelFactory.php:106 一致；`EventConfiguration` 惰性注册（:94）与 LazyEventDispatcher 实现一致
- docs/modules/otel/configuration.md:92-99（Telemetry Bean 注册 `register_shutdown_function`）与 OtelConfiguration.php:147-149 一致

### 2.2 文档代码示例正确性

本组没有模块文档，无 `docs/modules/<本组>/` 代码块可逐个执行。对其它文档中引用本组 API 的代码块做了静态核对（类名/方法名/签名/配置键），关键结果：

| 文档 | 代码块 | 状态 | 说明 |
|---|---|---|---|
| docs/concepts/configuration.md:164-172, 184-198, 214-232 | `env()` 用法 | **发现问题** | 非字符串默认值在 strict_types 下 TypeError（即 2.1 的 env() major 条目，已实际执行验证） |
| docs/modules/web/index.md:99-113 | config.php 示例 | **发现问题** | 同上（`env('APP_DEBUG', true)`） |
| docs/modules/logger/configuration.md:52-70 | config.php 示例 | **发现问题** | 同上（`env('LOGGING_CONSOLE', false)`） |
| docs/modules/di/bean-definition.md:14-22 | `Connection` Bean 示例 | **发现问题** | 构造签名与真实类不符（即 2.1 的 Connection 示例 minor 条目） |
| docs/guide/migration-v0.9.md:46-52 | `HttpClientException` 捕获示例 | 静态检查通过（未执行，原因：需要可用的 HTTP 端点与容器环境） | `kuiper\http\client\HttpClientException` 存在、`getPrevious()` 契约与 HttpRpcExecutorFactory.php:83-89 一致 |
| docs/modules/otel/index.md:205-222 | `RequestFinished` 订阅示例 | 静态检查通过（未执行，原因：需要 OTel SDK 运行环境） | `EventSubscriberInterface::getSubscribedEvents(): string[]`、`RequestFinished` 的 getter 与代码一致 |
| docs/modules/rpc/swoole-integration.md:133-157 | `SERVER_MODE=swoole` 启动示例 | 静态检查通过 | 全部环境变量名与 SwooleHttpRunner.php:55-66 一致（默认值偏差见 2.1 的 SWOOLE_LOG_LEVEL minor 条目） |
| docs/modules/otel/configuration.md:68-80 | container.php 配置类清单 | 静态检查通过 | 清单中 5 个类全部存在；`OtelConfiguration` 排在消费方之前的要求与 composer.json extra.kuiper.configuration 顺序一致 |

### 2.3 测试覆盖

实测（基线 commit）：`./vendor/bin/phpunit --no-coverage tests/db tests/http tests/runtime tests/event tests/helper` → **OK (222 tests, 392 assertions)**；全量 `tests/` → OK (2662 tests, 7323 assertions, 82 skipped)。

#### [major] db 模块 109 个源文件只有 2 个测试文件（7 个测试方法）
- 现有：db/tests/converter/JsonObjectConverterTest.php（3 个）、db/tests/sharding/rule/EqualToRuleTest.php（4 个），质量尚可（覆盖了异常分支）
- 完全无测试的公开 API（文档缺位 + 测试缺位双重风险）：
  - `Connection`（超时重连、retryable 错误重试、事务状态、事件分发——db/src/Connection.php:441 行核心逻辑）
  - `Statement`（where/in/orderBy 组装、doQuery 重试路径、lastInsertId——本次就从中挖出 2 个 major）
  - `Criteria`（where/or/not/alias/buildQuery 递归组装——541 行无一行测试）
  - `AbstractCrudRepository` / `CrudRepositoryInterface` 全部 27 个 CRUD 方法（683 行）
  - `TransactionManager` / `PooledTransactionManager` / `ConnectionPool`（事务回滚、连接归还）
  - `MetaModelFactory` / `MetaModel` / `NamingStrategy`（实体映射、命名、`#[Repository]` 探测）
  - `QueryBuilder`、其余 converter（DateTime/Bool/Json/PhpEnum/Primitive 8 个里只测了 1 个）、sharding 的 Strategy/Cluster/rule（5 个 rule 只测 1 个）
- 集成测试：tests/integration/ 下无 db 目录（cache/di/logger/serializer/web 都有）
- 建议：优先补 `Criteria`（纯函数，无需真实 DB，sqlite 内存即可）、`Statement`（用 sqlite::memory 实测，本次验证脚本已证明可行性）、`AbstractCrudRepository`（sqlite 走通 CRUD/事务/回滚），再补 tests/integration/db

#### [major] http 模块 18 个源文件只有 2 个测试文件（5 个测试方法）
- 现有：HttpRpcExecutorFactoryTest（multipart/数组返回/错误包装，质量好）、HttpProxyClientFactoryTest（2 个）
- 完全无测试：`HttpClientFactory`（**本次 blocker 就在此文件**，timeout/重试/日志中间件装配）、`HttpClientConfiguration`（配置合并、`envOptions()`、代理定义）、全部 attribute（GetMapping/HttpHeader/QueryParam）、`request/Request`/`request/File`、`HttpClientException`
- 建议：`HttpClientFactory::create()` 是纯函数（传 options 得 Client），用 `getConfig()` 断言即可低成本覆盖；补 timeout/connect_timeout/重试/中间件的矩阵测试

#### [major] event 模块 14 个源文件只有 1 个测试文件（2 个测试方法）
- 现有：LazyEventDispatcherTest（惰性注册 + 初始化期 dispatch 不重入，质量好）
- 完全无测试：`EventConfiguration::registerListeners`（`#[EventListener]` 扫描、`application.listeners`/`bootstrap_listeners` 三种注册路径、**静默丢弃分支**）、`EventDispatcher`（Symfony 委托 + reset）、`InMemoryEventDispatcher`、`NullEventDispatcher`、`StoppableEventTrait`、`attribute/Async`
- 建议：EventConfiguration 的监听器装配是 otel 埋点（TraceDbQuery、FlushTelemetryOnRequest）的接线点，值得按容器测试模式（参照 tests/Documentation）补 4-5 个用例

#### [major] console 模块 1 个源文件、0 个测试
- `ConsoleApplicationConfiguration`（`#[AsCommand]` 与 `#[Command]` 双协议注册、`application.commands`/`application.default_command`）完全无测试
- 建议：至少覆盖三种注册路径 + 空名 `#[Command]` 的报错路径（见 2.4 console minor 条目）

#### [major] runtime 模块 4 个测试文件质量不错，但核心运行路径无测试
- 现有（18 个测试）：AutoConfigurationLoaderTest（8，聚合/去重/缓存/开关，纯函数测试是好范例）、MappedRequestHandlerTest（4）、RequestLifecycleTest（4，覆盖成功/异常/无分发器/分发器抛异常，质量好）、RuntimeOptionsTest（2）
- 缺口：`Runtime::getRunner` 的模式选择与 `SERVER_MODE` 校验、`createContainer`/`loadConfig`（config 文件合并、显式清单合并、占位符替换）、`Psr15Runner::emit`（响应头/状态码写出）、`SwooleHttpRunner`/`FrankenPhpWorkerRunner`（本机已装 ext-swoole，SwooleHttpRunner 的 serverEnv→PSR-7 转换是纯函数可测）
- 建议：优先补 `Psr15Runner::emit`（php -S 下用 output 重定向即可）与 `SwooleHttpRunner::serverEnv`/`toPsrRequest`

#### [minor] helper 模块覆盖整体最好（190 个测试），但 `functions.php` 的 `env()` 零测试
- tests/helper 覆盖 Arrays(63)/Text(37)/Config(含 CastSemantics)/ComposerJson/EnumHelper，质量好
- 缺口：`env()`（**本次 major#2 就在此函数**，被所有 Configuration 依赖却无一行测试）、`JsonSerializableTrait`、`ConfigAwareTrait`、`describe_error()`
- 建议：`env()` 用 `putenv`+`$_ENV` 矩阵补 6-8 个用例（"0" 值、非标量、getenv 回落、非 CLI SAPI 注释行为）

### 2.4 Clean Code

仓库自身静态检查（已实际执行）：`vendor/bin/phpstan analyse src/{db,http,runtime,event,helper,console}`（level 9）→ **No errors**；`vendor/bin/php-cs-fixer fix --dry-run` 六个模块 → **0 of 109/18/9/14/10/1 files can be fixed**。以下问题均为静态检查覆盖不到的：

#### [blocker] `HttpClientFactory::create` 只配置 `timeout` 时会被覆盖回 60s —— `HTTP_CLIENT_TIMEOUT` 配置项实际无效
- 位置：src/http/client/HttpClientFactory.php:42-45
  ```php
  if (!isset($options['timeout'], $options['connect_timeout'])) {
      // set default timeout
      $options['timeout'] = 60.0;
  }
  ```
- 事实（已执行验证）：`isset($a, $b)` 要求**两者都设置**才为 true，条件写反了本意「两者都未设置才用默认值」。实测矩阵：
  | 传入 options | 生效 timeout |
  |---|---|
  | `['timeout' => 5.0]` | **60.0（用户配置被覆盖）** |
  | `['timeout' => 5.0, 'connect_timeout' => 2.0]` | 5.0 |
  | `['connect_timeout' => 2.0]` | 60.0 |
  | `[]` | 60.0 |
  | `['timeout' => 5.0, 'logging' => false, 'log_format' => null, 'retry' => 0]`（即 `application.http_client.default` 的实际形态） | **60.0** |
- 影响链：`HttpClientConfiguration::getDefinitions()`（HttpClientConfiguration.php:45）注入 `'timeout' => (float) env('HTTP_CLIENT_TIMEOUT', '60.0')`，且**从不注入 `connect_timeout`** → 走默认配置的所有 HTTP 客户端（含 OTEL 开启后自动挂埋点的默认客户端）timeout 恒为 60s，`HTTP_CLIENT_TIMEOUT=5` 这类配置被静默忽略
- 建议：改为 `if (!isset($options['timeout']) && !isset($options['connect_timeout']))`，并补矩阵测试（见 2.3 http 覆盖缺口）

#### [major] `env()` 把值为 `"0"` 的环境变量当作未设置
- 位置：helper/src/functions.php:20 — `$_ENV[$name] ?? $_SERVER[$name] ?? (getenv($name) ?: null)`
- 事实（已执行验证）：`putenv('FEATURE_FLAG=0')` 后 `env('FEATURE_FLAG', '1')` 返回 `'1'`，而 `getenv()` 返回 `'0'`。`"0"` 是合法配置值（端口 0、开关 0），被静默替换成默认值
- 影响：所有 Configuration 的 env 回落都受影响，属基础函数语义错误
- 建议：改为 `$value = ... ?? getenv($name); return false === $value || null === $value ? $default : (string) $value;` 并补测试

#### [minor] `Statement::close()` 对已初始化 typed property 使用 `unset`
- 位置：db/src/Statement.php:103 — `unset($this->lastInsertId)`（属性声明在 :51 `private ?string $lastInsertId = null`）
- 事实（已执行验证，sqlite::memory）：`close()` 后调用 `getLastInsertId()` 抛 `Error: Typed property kuiper\db\Statement::$lastInsertId must not be accessed before initialization`，而接口契约（StatementInterface、migration-v0.9.md:33）承诺返回 `?string`
- 建议：改为 `$this->lastInsertId = null;`

#### [minor] `Statement::doQuery` 对 retryable 错误直接断开重连重试，事务中被静默执行
- 位置：db/src/Statement.php:492-504 — catch `PDOException` 且 `ErrorCode::isRetryable` 时 `$conn->disconnect(); $conn->connectToDatabase();` 后重跑
- 事实：重试路径不检查 `inTransaction()`。事务中途 server-gone（2006/2013）时：事务里前序写入随旧连接丢失，但当前语句在新连接上重跑成功、外层事务继续走 commit 路径（`Connection::commit` 在新连接上大概率返回 false/抛错，行为不确定）；INSERT 重跑还有重复插入风险
- 建议：`inTransaction()` 时禁止重试（直接抛出，让事务回滚保证一致性）
- 注：属历史遗留行为，非本次新增；但影响面大，建议修复

#### [minor] `ConnectionPool::release` 对仍在事务中的连接静默吞掉、不归还也不记日志
- 位置：db/src/ConnectionPool.php:44-51 — `if ($connection->inTransaction()) { return; }`
- 事实：连接既不回池也从 coroutine 缓存里不清除（非协程时cid恒为0），如果外层 `rollBack()` 本身失败（`TransactionManager.php:37-39` 中 rollBack 抛错会顶替原异常），连接永久泄漏且无任何可观测信号
- 建议：至少 `error_log`/事件告警；同时 `TransactionManager::transaction` 的 catch 里应 try/finally 保护 rollBack，避免吞掉原始异常

#### [minor] db 声明的异常体系基本未接线（半成品 API）
- 位置：db/src/exception/{DataAccessException,DataIntegrityViolationException,NonTransientDataAccessException,TransientDataAccessException,ConfigurationException}.php、db/src/constants/SqlState.php:15（`INTEGRITY_CONSTRAINT_VIOLATION`）
- 事实：全库 grep 确认 `DataIntegrityViolationException`/`NonTransientDataAccessException`/`TransientDataAccessException`/`ConfigurationException` 无任何使用点；`Connection`/`Statement` 向上抛裸 `\PDOException` 与 `\RuntimeException`。使用者无法按「Spring Data 式」异常契约写 catch
- 建议：要么在 Statement/Connection 出口统一翻译（如 23000 → DataIntegrityViolationException），要么删掉未用类，避免误导

#### [minor] `Criteria::orderBy` 接受 `array&lt;mixed&gt;`，非 `Sort` 元素被静默转成空串生成非法 SQL
- 位置：db/src/Criteria.php:443-447 — `array_map(fn ($sort) => $sort instanceof Sort ? (string) $sort : '', ...)`
- 事实（已执行验证）：`$c->orderBy([Sort::descend('id'), 'name'])` 生成的 SQL 为 `ORDER BY id DESC,`（尾随逗号）→ 运行时 SQL 语法错误
- 建议：非 Sort 元素直接抛 `InvalidArgumentException`（同模块 `Statement::table` 对未知 query 类型就是这么做的）

#### [minor] ORDER BY / 表名等标识符直接拼接，无转义或白名单，文档也无警示
- 位置：db/src/criteria/Sort.php:44（`__toString` 拼列名）、db/src/event/listener/AutoCreateShardTable.php:33-37（表名拼进反引号）、db/src/AbstractCrudRepository.php:645-650（`case \`$idColumn\``）
- 事实：绑定位都参数化了（好），但标识符来自调用方/元数据。`Criteria::orderBy` 是最容易被直接接上 GET `sort` 参数的入口，框架层面无防护、无文档警告
- 建议：至少在（未来补写的）db 文档中写明「排序列必须白名单化」；可选在 Sort::of 里校验合法标识符模式

#### [minor] `LogStatementQuery` 无条件记录绑定参数值，可能带出敏感数据；阈值/截断硬编码
- 位置：db/src/event/listener/LogStatementQuery.php:41-58 — `$stmt->getBindValues()`（最多 10 个）进日志上下文；慢查询阈值 1000ms、SQL 截断 500 字符为魔法数字
- 影响：`DB_LOGGING=true` 时 UPDATE password 等绑定值明文进日志
- 建议：提供脱敏钩子或只记参数个数；阈值提为常量/配置

#### [minor] `HttpRpcExecutorFactory` 若干健壮性缺口
- :138 错误信息中方法名占位是 `'?'`（闭包未捕获 `$method`）：`Method App\Api::? has no parameter $id`
- :189-191 参数为 `Request` 对象时直接 `return $value->getOptions()`，丢弃已解析的 query/params，且 `request/Request` 类无任何文档说明此语义
- :204-208 对象参数 normalize 出非数组（标量）时**静默丢弃**该参数
- :223 `fopen($path, 'rb')` 不检查返回值，文件不存在时 `contents=false` 产生难懂的 Guzzle 报错
- :83-89 只包装 `ConnectException`/`RequestException`，`TransferException`（如重定向过多）漏网，与 migration 文档「异常统一包装」承诺不完全一致
- 建议逐条补齐校验与错误信息

#### [major] `HttpClientConfiguration::envOptions` 只读 `$_ENV`，与 `env()` 的取值链不一致
- 位置：src/http/client/HttpClientConfiguration.php:83-95 — 直接 `foreach ($_ENV ...)`，不回落 `$_SERVER`/`getenv()`
- 事实（已执行验证）：`putenv('HTTP_CLIENT_FOO__TIMEOUT=7')` 后 `env()` 能读到 `'7'`，`envOptions()` 返回 `[]`。CLI/容器里最常见的「进程环境变量」注入方式对 `HTTP_CLIENT_&lt;FQCN&gt;__&lt;OPT&gt;` 覆盖语法**完全失效**（仅 .env 文件值可见）——该覆盖语法本身也无任何文档说明（见 2.6）
- 建议：改用 `kuiper\helper\env()` 同款取值链，或在文档明确「仅 .env 生效」

#### [major] `AutoConfigurationLoader` 用 `getenv()` 而非框架统一的 `env()`
- 位置：runtime/src/AutoConfigurationLoader.php:62
- 事实（已执行验证）：Symfony Dotenv `bootEnv()` 后 `AUTO_CONFIGURATION_ENABLED=false` 只进 `$_ENV`/`$_SERVER`，`getenv()` 返回 false → **写在 .env 里的开关无效**，只能走进程环境变量。docblock（:49）宣称「设环境变量 `AUTO_CONFIGURATION_ENABLED=false` 可整体关闭」，对 kuiper 用户最自然的 .env 路径不生效，且该变量无文档说明取值链差异
- 建议：改 `env('AUTO_CONFIGURATION_ENABLED')`（helper 已在 composer autoload files 中）

#### [minor] 自动装配缓存写入非原子且直接 `include`
- 位置：runtime/src/AutoConfigurationLoader.php:73-83（include）、:249-254（`@file_put_contents` 直写）
- 事实：并发进程（fpm 多 worker 冷启动、Swoole 多 worker 同时 onWorkerStart）下，一个进程可能 `include` 到另一个进程写了一半的缓存文件 → PHP Parse Error 直接 Fatal，无降级路径；缓存键是 `md5($projectDir)` 落在共享 `/tmp`，无写权限校验，本机多用户场景存在被预写投毒的理论面
- 建议：写临时文件 + `rename()` 原子替换；`include` 外套 `try/catch (ParseError)` 降级为重新聚合

#### [minor] `filter_var` 非法值语义意外
- 位置：runtime/src/AutoConfigurationLoader.php:63 — `filter_var('2', FILTER_VALIDATE_BOOLEAN)` 返回 null → `!null` 为 true → 关闭自动装配。任何拼错的值（"TRUE "、"yes "）都会静默关闭功能而非报错
- 建议：非法值打日志并按 true 处理（开关类变量的常规语义）

#### [minor] `Runtime::createComponentScanLogger` 每次容器构建都先构建一个临时容器，且吞异常时变量未用
- 位置：runtime/src/Runtime.php:348-361 — `catch (\Throwable $e)` 中 `$e` 未使用（cs-fixer 报不了的死变量）
- 事实（已执行测量）：临时容器构建约 0.27ms/次——绝对量不大，但 php-fpm 模式每请求都要跑一遍（容器每请求重建），且该 logger 只服务于组件扫描调试
- 建议：用 `APP_DEBUG`/独立环境变量门控，debug 关闭时直接返回 null

#### [minor] `EventConfiguration::registerListeners` 对不满足任何分支的监听器静默丢弃
- 位置：event/src/EventConfiguration.php:86-102 — 三个 if/elseif 都不命中时无 else，不注册、不报错、不日志
- 场景：`application.listeners` 里配了一个既没实现 `EventListenerInterface`/`EventSubscriberInterface` 又不可调用的类（或拼错类名——`$container->get()` 抛错属于后者；前者如普通类实例则完全静默）
- 建议：最后加 else 分支抛 `InvalidArgumentException` 或至少 warning 日志

#### [minor] `application.bootstrap_listeners` 与 `application.listeners` 语义完全相同
- 位置：event/src/EventConfiguration.php:109-118 — 两段循环代码逐字相同
- 事实：v0.8 的 `bootstrap_listeners` 在 v0.9 与 `listeners` 无任何行为差异；无文档解释为何并存
- 建议：保留 `listeners`，`bootstrap_listeners` 标记 deprecated 或删除

#### [minor] console：`#[Command]` 不带名字且命令类未取名时报错信息无指向性
- 位置：console/src/ConsoleApplicationConfiguration.php:61-72 — `$command->setName($attribute->getName())`，attribute 默认名是 `''`（di/src/attribute/Command.php:22）
- 事实（已执行验证）：`setName('')` 抛 `Symfony\Component\Console\Exception\InvalidArgumentException: Command name "" is invalid`，信息里看不到是哪个类
- 建议：注册前校验空名并抛出带类名的异常；`application.commands` 的值（:49-51）也未校验必须字符串，拼错延迟到运行时才暴露

#### [nit] 重复/孤儿 docblock（静态检查不报，影响 IDE 与 phpdoc 生成）
- helper/src/EnumHelper.php:18-22（`$reflectionCache` 两个连续 docblock）、:63-72 与 :73-79（`fromName` 前两个 docblock，前者成孤儿）
- runtime/src/Runtime.php:363-370 与 :371-373（`configureComponentScanCache` 描述性 docblock 与 `@param` docblock 分裂，前者丢失）
- db/src/AbstractCrudRepository.php:614-619 与 :660-665（`extractIdValues` 前的 docblock 重复两次）
- db/src/Criteria.php:68 `final private function __construct()` —— private 已禁止继承，final 多余

#### [nit] 过时/失准的注释
- helper/src/Text.php:22-24 docblock 示例调用 `CaseFormat::camelCase(...)`——`CaseFormat` 类不存在（全库 grep 确认），应为 `Text::camelCase`
- helper/src/Text.php:83,110 `@deprecated` 无 `@see` 替代方案、无版本号（`str_starts_with`/`str_ends_with` 是显然去向）；而 db/src/criteria/ExpressionClause.php:44 `isLikeClause()` 还在调用 deprecated 的 `Text::endsWith`
- event/src/EventSubscriberInterface.php:23-25 docblock 写 "Returns the event name"，实际返回 `string[]`
- db/src/metadata/MetaModelFactoryInterface.php:23 `create()` 标 `@throws MetaModelException`，`createFromRepository()`（同样会抛，MetaModelFactory.php:98 抛的还是 `InvalidArgumentException` 与 :106 的 `MetaModelException` 两种）未标

#### [nit] 死代码
- db/src/TransactionManager.php —— 容器绑定的是 `PooledTransactionManager`（DbConfiguration.php:78），非池化版无使用点
- db/src/Connection.php:433-437 `isRetryableError()` 与 `ErrorCode::isRetryable()`（constants/ErrorCode.php:21-25）重复且无调用方
- src/http/client/attribute/HttpClient.php:49-57 `getProtocol()`/`getEndpoint()` 无任何使用点
- helper/src/JsonSerializableTrait.php —— 框架内零使用（docblock 自述「供外部项目复用」，建议移入说明文档而非留在 src）
- event/src/attribute/Async.php、AsyncEventDispatcherInterface.php —— 已 `@deprecated` 占位（migration-v0.9.md:158 有说明，处理方式 OK，仅提示纳入删除计划）

#### [nit] 重复代码
- runtime/src/Psr15Runner.php:69-79 与 runtime/src/FrankenPhpWorkerRunner.php:86-96 的 `emit()` 逐字重复（10 行），建议提取共享
- helper/src/Config.php:222-236 `setValue()` 的 `$prefix` 参数在整条递归链上从未被读取（死参数）

### 2.5 设计审核

#### [minor] db 对 swoole 的软耦合方向可商榷
- 证据：db/src/AbstractCrudRepository.php:20,542（`kuiper\swoole\coroutine\Coroutine`）、db/src/ConnectionPool.php:16,55、db/src/DbConfiguration.php:43-44（`kuiper\swoole\Application`、`PoolFactoryInterface`）
- 事实：库层依赖运行时层（`class_exists` 守卫 + `Coroutine::getContext()` 兜底静态实现，功能上无硬依赖）；但依赖方向与分层意图相反，SwooleHttpRunner（runtime）又反过来装配 db。建议将「协程上下文/池」抽象为 db 侧接口（如 `CoroutineContextInterface`），swoole 提供实现——现状能跑，属于历史债务

#### [minor] `Connection extends \PDO` 的惰性代理子类模式很巧妙但契约脆弱
- 证据：db/src/Connection.php:54-85 不调父类构造，覆写全部方法；migration-v0.9.md:20-26 已记录 PHP 8.4 `PDO::connect()` 静态化的兼容问题（改名 `connectToDatabase` 规避）
- 事实：`exec()/query()` 用 `@` 抑制 + 手工 retry，`prepare()` 却无 retry（Connection.php:302-312 与 :316-345 行为不对称）；`PDO::quote` 的数组语义是自造扩展。建议在补文档时把「哪些 PDO 方法被覆写、语义差异」列成表，否则使用者按 PDO 心智模型写代码会踩坑
- 值得肯定：`connectToDatabase` 命名规避 8.4 冲突的处理干净利落

#### [minor] `Runtime` 类承担了过多职责（454 行，7 项独立关注点）
- 证据：runtime/src/Runtime.php —— 容器构建（:259-335）、config 加载（:420-441）、路径解析（:446-453）、组件扫描缓存（:363-418）、扫描 logger 引导（:338-361）、runner 选择（:90-128）、事件分发器获取（:184-205）
- 事实：`createContainer` 一个方法 77 行、嵌套 3 层；每加一种运行模式/配置开关都集中改这一个类
- 建议：拆 `ContainerFactory` 与 `ComponentScanCacheFactory`（纯静态可测），`Runtime` 只留 SymfonyRuntime 适配与 runner 选择

#### [minor] `HttpClientConfiguration::createHttpClientProxy` 闭包工厂过长且捕获 `$this` 语义混乱
- 证据：src/http/client/HttpClientConfiguration.php:100-178 —— factory 闭包 50+ 行，同时捕获 `$self` 与 `$this`（:113 用 `$this->envOptions`、:121 用 `$self->httpClient`，两者同物）
- 事实：闭包内构造 HttpProxyClientFactory、解析 normalizer/docBlockFactory/responseParser 四件事，难以单测；`$this` 在 static 闭包内外混用是潜在误改点
- 建议：抽 `createClientForComponent()` 私有方法，闭包只做转发

#### （值得肯定的设计，避免报告只言负面）
- `RequestLifecycleTrait`（runtime/src/RequestLifecycleTrait.php）把三种 runner 的事件语义收口为一个 trait，分发失败不影响业务、只 error_log，配套 4 个测试覆盖全部路径——本组设计+测试结合最好的部分
- `AutoConfigurationLoader::aggregate()` 纯函数与 `load()` I/O 分离，聚合规则（kuiper 前缀优先、按包名排序稳定输出、显式清单去重）可测试且有 8 个测试
- `LazyEventDispatcher`（event/src/LazyEventDispatcher.php）用 `initializing` 标志防重入、失败保持未初始化可重试、重试前 `reset()` 防重复注册——干净地解决了 v0.9 无 boot 阶段的监听器循环依赖问题
- db 的 converter 体系（`AttributeConverterRegistry::createDefault()` + `#[Convert]`）扩展点清晰，`PhpEnumConverter` 依据 `\UnitEnum` 自动识别，替代 deprecated 的 `#[Enumerated]` 是正确的简化
- `DbConfiguration` 用 `#[ConditionalOnClass(Channel::class)]` 在 Swoole/非 Swoole 间切换连接池 Bean（DbConfiguration.php:96-111），与全库条件装配模式一致
- helper 测试（190 个）是六个模块里的覆盖率标杆，`ConfigCastSemanticsTest` 把「与 PHP 强制转换语义一致」这一契约显式固化，值得推广

### 2.6 文档缺口评估与建议大纲（按优先级）

缺文档影响面评估的排序原则：① 使用者必然会遇到的 API；② 行为错误会造成线上问题的语义（连接/事务/超时/异常契约）。

**P0 — db**（线上事故代价最大、使用门槛最高、零文档）
建议 5 篇（参照 `docs/modules/cache/` 的 index/configuration/testing 组织）：
1. `index.md` — 模块概览：实体建模 attribute 全清单（`#[Entity]#[Table]#[Id]#[Column]#[NaturalId]#[Transient]#[Convert]#[CreationTimestamp]#[UpdateTimestamp]#[Enumerated(deprecated)]`）、`#[Repository]` 与 `MetaModelFactory` 的关系、与 Aura SqlQuery 的关系
2. `configuration.md` — `application.database.*` 全部键（driver/host/port/user/password/name/charset/table_prefix/logging）+ `DB_*` 环境变量表 + Swoole/非 Swoole 连接池差异（`ConditionalOnClass(Channel)`）+ **长连接行为**（默认 300s 连接年龄断开重连、`TimedOutEvent`、`longRunning` 关闭方式）+ 事务中重试语义警示
3. `repository.md` — `CrudRepositoryInterface` 27 个方法速查 + `Criteria` 查询 DSL（where/in/orderBy/分页/alias/filter）+ **排序列必须白名单**的安全注记 + `AbstractCrudRepository` 定制点
4. `transactions.md` — `TransactionManager`/`PooledTransactionManager` 语义：嵌套调用复用外层事务（`inTransaction()` 判断）、异常回滚保证、与连接池交互、**事务中连接不可归还**的行为
5. `events-and-testing.md` — `db/event` 全事件表（Connected/Disconnected/SqlPrepared/SqlExecuted/SqlQueried/StatementQueried/TimedOut/ShardTableNotExist + Persist 双事件现状）、`LogStatementQuery`/`AutoCreateShardTable` 监听器、sqlite/内存库测试建议

**P0 — http**（声明式客户端是主要出站通道，零文档）
建议 4 篇：
1. `index.md` — `#[HttpClient]` 声明式客户端快速上手（接口 + `#[GetMapping]` + 返回类型自动反序列化）、`responseParser` 自定义
2. `configuration.md` — `application.http_client.default.*`（timeout/**注意当前 timeout 的默认注入形态**/logging/log_format/retry/middleware）+ `HTTP_CLIENT_TIMEOUT/RETRY/LOGGING/LOG_FORMAT` + `HTTP_CLIENT_&lt;FQCN&gt;__&lt;OPT&gt;` 覆盖语法**及其只认 .env 不认进程环境变量的限制**（或修复后写明）+ 命名客户端与 `application.http_client.&lt;name&gt;` 配置
3. `attributes.md` — `RequestMapping` 系列方法 attribute、`#[HttpHeader]`（类/方法/参数三级）、`#[QueryParam]`、路径占位符 `{param}`、`request/Request`（透传 Guzzle options）与 `request/File`（multipart）的语义
4. `testing.md` — Guzzle MockHandler / `HttpClientFactoryInterface` 替身

**P1 — runtime**（v0.9 新特性、otel 文档已反向依赖）
建议 4 篇：
1. `index.md` — 三种 runner（Psr15Runner/SwooleHttpRunner/FrankenPhpWorkerRunner）与 `SERVER_MODE` 选择矩阵（rpc/swoole-integration.md 已有雏形，应抽正）
2. `configuration.md` — `SERVER_MODE`/`SWOOLE_HOST/PORT/WORKER_NUM/MAX_REQUEST/LOG_LEVEL/ENABLE_COROUTINE`/`SWOOLE_ALLOW_FORK_FALLBACK`/`FRANKENPHP_WORKER/LOOP_MAX`/`AUTO_CONFIGURATION_ENABLED`（**注明须进程环境变量**，或修复）/`COMPONENT_SCAN_CACHE_*` 全表 + `extra.kuiper`（configuration/component-scan/config-file）聚合规则
3. `request-lifecycle.md` — `RequestStarted`/`RequestFinished` 字段、三 runtime 时机一致性、与 OTel 冲刷（`FlushTelemetryOnRequest`）的关系、`MappedRequestHandler` 分流用法（web+rpc 同端口）
4. `testing.md` — runner 单测思路与容器隔离

**P1 — event**（监听器注册路径无任何说明，otel/resilience 都依赖）
建议 3 篇：
1. `index.md` — PSR-14 委托 Symfony、`EventDispatcher`/`LazyEventDispatcher`/`InMemory`/`Null` 四实现选型、`StoppableEventTrait` 停播语义
2. `configuration.md` — 监听器三种注册方式（`#[EventListener]`+`EventListenerInterface` / `EventSubscriberInterface` / `application.listeners` 配置）+ **不满足任何方式的监听器会被静默忽略**的现状（或修复后写明报错行为）
3. `testing.md` — `InMemoryEventDispatcher` 断言事件、`EventDispatcherAwareTrait` 测试替身

**P2 — helper**（`env()`/`Config` 被所有 Configuration 依赖，概念文档已有但未讲契约）
建议 3 篇：
1. `index.md` — `env()` 契约：**只接受 `?string` 默认值、返回 `?string`**、`"0"` 值行为（修复前后写法）、CLI 与 php -S/.env 的可见性差异（memory:kuiper-env-variables-order 已有素材）、`describe_error()`
2. `config.md` — `ConfigInterface` API 语义表：`merge`（列表追加）/`replace`（覆盖）/`mergeWhenAbsent`/`getInt/getBool` 与 PHP cast 对齐（ConfigCastSemanticsTest 已固化）、`{key}` 占位符语法与 **未知键抛异常**、`ENV.*` 前缀含义
3. `arrays-and-text.md` — 高频 API 速查 + deprecated 清单（`Text::startsWith/endsWith` → `str_starts_with/str_ends_with`）

**P3 — console**（面窄）
1 篇 `index.md` — `#[AsCommand]`（推荐）与 `#[Command]`（兼容）双写法、`application.commands`/`application.default_command`、与 `SERVER_MODE` 的关系（migration-v0.9.md:218 已有段落可扩写）

### 2.7 跨模块文档偏差汇总（其它文档描述本组模块不准确之处）

| # | 级别 | 文档位置 | 偏差 |
|---|---|---|---|
| 1 | major | docs/concepts/configuration.md:166-167,218-221 | `DB_DATABASE`/`DB_USERNAME` → 实际 `DB_NAME`/`DB_USER`（DbConfiguration.php:64-66） |
| 2 | major | docs/concepts/configuration.md:87-89,165,247 等；web/index.md:107-110；web/error-handling.md:394,497,615；logger/configuration.md:58,64；logger/index.md:193 | `env()` 布尔/整数默认值写法：strict 下 TypeError、弱类型下返回字符串（functions.php:16） |
| 3 | minor | docs/modules/rpc/swoole-integration.md:146 | `SWOOLE_LOG_LEVEL` 默认值写 1，代码是 4（SwooleHttpRunner.php:66） |
| 4 | minor | docs/modules/di/bean-definition.md:19-21 | `Connection` 构造示例与 `kuiper\db\Connection` 真实签名冲突 |
| 5 | ~~minor~~ **已修复** | docs/concepts/application-lifecycle.md:13-50 等 | 通篇以 v0.8 的 `Application::create()` 为起点讲解生命周期，该类 v0.9 已移除（migration-v0.9.md:162 明确由 `Runtime` 取代）；文档未更新。**2026-11-30 复核：已改写为 v0.9 Runtime 写法，并修正不实的「路由缓存 runtime/router/」描述** |
| 6 | ~~nit~~ **已修复** | 仓库根 CLAUDE.md | 「应用初始化流程」描述 `src/Application.php`/`src/config.php` 项目结构——v0.9 单包仓库不存在这些文件，CLAUDE.md 是 v0.8 时代的（影响后续 AI 辅助开发的准确性）。**2026-11-30 复核：CLAUDE.md 已重写为 v0.9 monorepo 现状（commit b00ba910），此条已不再成立** |

---

## 三、值得肯定的做法

（见 2.5 末尾，不重复：RequestLifecycleTrait、AutoConfigurationLoader 纯函数化、LazyEventDispatcher、converter 体系、条件装配一致性、helper 测试质量。）

另补充两点：
- **测试可跑性**：全量 2662 个测试 20 秒内跑完且全绿，`tests/db` 用 sqlite::memory 的思路（本次验证脚本复用了同样做法）值得推广到 db 模块的补测
- **静态检查基线高**：phpstan level 9 + cs-fixer 六模块零问题，说明「历史遗留问题」基本都是语义层面的（测试缺口、契约不一致），不是风格债

## 四、本次实际执行的验证

| 命令 | 结果 |
|---|---|
| `./vendor/bin/phpunit --no-coverage tests/db tests/http tests/runtime tests/event tests/helper` | OK (222 tests, 392 assertions) |
| `./vendor/bin/phpunit --no-coverage tests/`（全量） | OK (2662 tests, 7323 assertions, 82 skipped, 8 warnings) |
| `./vendor/bin/phpstan analyse src/db src/http src/runtime src/event src/helper src/console` | `[OK] No errors`（level 9, treatPhpDocTypesAsCertain: false） |
| `./vendor/bin/php-cs-fixer fix --dry-run`（六模块逐个） | 全部 0 violations（109/18/9/14/10/1 个文件） |
| HttpClientFactory timeout 实测脚本（/tmp/kuiper-audit/timeout_check.php） | `timeout only → timeout=60.0`、`timeout+connect → timeout=5.0`（证实 blocker） |
| env() vs `$_ENV` 取值链实测（env_check.php） | `getenv`/`env()` 可见、`$_ENV` 不可见（证实 http envOptions 与 AutoConfigurationLoader 两个问题） |
| `.env` → Dotenv bootEnv 实测（envtest/check.php） | `$_ENV`/`$_SERVER` 有值、`getenv()` 为 false（证实 AUTO_CONFIGURATION_ENABLED 经 .env 无效） |
| Statement close 后读取实测（statement_check.php，sqlite::memory） | `Error: Typed property ... must not be accessed before initialization` |
| Config 占位符实测（config_check.php） | `{ENV.APP_NAME}` 正常替换；`{ENV.NOT_SET}` 抛 `InvalidArgumentException` |
| Criteria orderBy 实测（criteria_order3/4.php） | 混入非 Sort 字符串生成 `ORDER BY id DESC,` 非法 SQL |
| env("0") 语义实测（env_zero.php） | `env('FEATURE_FLAG', '1')` 返回默认值 `'1'`，`getenv` 实际返回 `'0'` |
| 空名命令实测（console_check.php） | `setName('')` → `InvalidArgumentException: Command name "" is invalid` |
| 临时 logger 容器构建耗时（perf_logger.php，50 次取均值） | ≈0.27ms/次 |
| 文档类名引用核对脚本（doc_refs.php，otel 4 篇 + migration 全文） | 命中的不存在类均为文档刻意标注的「已移除」项，无未知漂移 |

## 五、待确认

1. **Swoole 真实服务器行为**（本机已装 ext-swoole 但未起服务器）：`SwooleHttpRunner` 在 `SWOOLE_ENABLE_COROUTINE=true` 时不改写超全局变量（SwooleHttpRunner.php:83-87）——协程下依赖 `$_GET` 的旧代码会读到别的请求的值还是空值，未实测；`onWorkerStart` 中 `applicationFactory` 抛错时 Swoole 的报错表现也未实测。
2. **FrankenPHP worker 循环**：`FRANKENPHP_WORKER` 自动识别与 `header()` 在多次循环间的头部累积行为（FrankenPhpWorkerRunner.php:86-96），无运行环境。
3. **MySQL retryable 重试的真实语义**：`ErrorCode::isRetryable` 只认 2006/2013，事务中被重试的完整后果需要真实 MySQL 断连演练（参照 memory:ip-server-client-resilience-demo 的做法）。
4. **`examples/` 中 db/http 相关示例**未实际部署运行（examples 是独立 composer 项目）。
5. `docs/concepts/*` 四篇文档不属于任何模块组，本次只核对了与六模块相关的部分（configuration.md 的 env()/DB 节、application-lifecycle.md 的入口流程），其余内容未审。
