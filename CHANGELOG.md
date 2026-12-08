# Changelog

本文件记录 Kuiper 框架所有值得注意的变更。

格式遵循 [Keep a Changelog](https://keepachangelog.com/zh-CN/1.1.0/)，
版本号遵循 [语义化版本](https://semver.org/lang/zh-CN/)。

本项目是 monorepo，按组件独立发包（`kuiper/web`、`kuiper/db`、`kuiper/rpc` 等）。
版本号对**所有子包统一**；各子包的 changelog 以本文件为准。

## [Unreleased]

### 变更
- **仓库布局**：根目录清理重组——`benchmarks/`、`ci/`、`bin/`、`scripts/` 集中到 `tools/`，
  `phpdoc.dist.xml` 随迁 `tools/`；`CONTRIBUTING.md`、`SECURITY.md` 移入 `docs/`，
  一次性历史报告 `reports/quality-pilots/` 归档到 `docs/reviews/`。引用已同步更新
  （workflows、`Justfile`、`composer.json` scripts、`.gitattributes`、`.gitignore`、
  CLAUDE.md 与文档）；模块包目录与工具自动发现约定的配置（`phpunit.xml`、
  `phpstan.neon.dist`、`.php-cs-fixer.dist.php`、`.php-version`）位置不变
- **删除零引用开发工具配置**：`infection.json5`、`phpunit.pilot-serializer.xml`、
  `.docreader` + `.githooks/`（版权头 hook 无 CI / php-cs-fixer 强制，随附
  `bin/add-docreader.php` 与 `just hooks` 一并移除）、`.gitignore` 的 infection 死条目

## [0.9.5-RC1] - 2026-12-05（预发布）

### 新增
- otel logs 信号：`kuiper\otel\log\OtelLogHandler`（Monolog → OTel LogRecord，OTLP `/v1/logs` 导出，BatchProcessor + shutdown flush）；配置 `application.otel.logs.enabled/level`（`OTEL_LOGS_ENABLED`/`OTEL_LOGS_LEVEL`），logger 支持 `'otel'` handler 类型
- 异常结构化上报：`exception.type` / `exception.message` / `exception.stacktrace`（semconv），previous 链 5 级展开，单属性 8KB 截断（`ExceptionAttributeMapper`）
- 信号开关解耦：`otel.logs.enabled` 独立于 `otel.enabled`，只开 logs 不再启动失败；组合矩阵测试覆盖

### 修复
- runtime：component-scan 临时容器剥 otel handler，消除启用 otel logs 后每次启动的 stderr 噪音（#52）
- otel 配置组合：logs-only 时真实容器 get(LoggerInterface) 抛裸 InvalidDefinition 改为可读报错（#53）
- 拆包仓 CI：11 个红仓补 require-dev 跨组件依赖与 config.allow-plugins，otel 包自备协程 trait（依赖方不再依赖 autoload-dev 下发的 trait）
- 文档站快照式发布（docs-deploy 改为 tag 触发）与 benchmark 周度趋势 job（bench-weekly，非门禁）

### 变更
- GitHub Actions 全部远程 uses 改 commit SHA pinning（#18）
- docs-deploy 触发从 push v0.9 改为 tag（`v*`）触发；热修通道 workflow_dispatch

## [0.9.4] - 2026-12-04（正式版）

首个稳定版（v0.9.4-RC1 ~ RC5 五轮预发布后转正）。

### 新增
- RPC 零配置寻址：客户端注解只写 `ns` 即可调用（ns 即 K8s Service 名，默认端口 8000）
- 两层 RPC 访问日志：传输层 access.log 覆盖 /rpc + 语义层 rpc-access.log（业务成败/error_type/error_code）
- 错误报文 v0.8 向后兼容（v0.9 客户端可解析 v0.8 服务端错误报文）与 codec 误配告警
- 包内 ci.yml：16 个拆包仓独立 CI
- `composer test:db`（job-queue-server）与基准基线（benchmarks/）

### 修复
- CoroutineAwareLock：修复 SingleConnectionPool 线程级锁在协程内持锁让出死锁
- 错误报文 v0.8 双向兼容解析（含 `allowed_classes=false` 防反序列化攻击面）
- Runtime 容忍缺失 .env（dotenv 成为硬依赖后缺失 .env 不再 Fatal）
- 136 处 skip 守卫治理（解除类级屏蔽暴露并修复断言缺陷与产品死锁）

### 变更
- PHP 下限 8.2；symfony 安全下限 6.4.51/7.4.24（由 serializer 决定；runtime 自身 6.4.40/7.4.12）
- 上游业务错误码原样透传（不再一律归并 1011400）
- `kuiper/runtime` 硬依赖 `symfony/dotenv`（缺失 .env 静默跳过）
- `NamespaceAsHost` 复活为运行时兜底中间件（endpoint host 为空时用 ns 补齐）

> RC 期（RC1–RC5）的逐条变更已合并入本节；RC 与正式版无功能差异，
> 仅 dotenv 容忍与 8.6 兼容为 RC5 之后新增。

### Added

- **runtime**：`symfony/dotenv`（`^6.4 || ^7.4`）提为 `kuiper/runtime` 的 **`require`
  硬依赖**（根包 `composer.json` 的 `require` 同步声明）。此前 dotenv 仅由根包
  `require-dev` 携带，`composer install --no-dev` 的生产镜像装不到它，而
  `SymfonyRuntime` 在 `class_exists(Dotenv::class)` 为假时**静默跳过** `.env`
  加载——entrypoint / chart 聚合出的配置静默失效、应用回落到默认值，无异常可依
  （ip-server 在 minikube helm 部署中实际踩到，参考其 `73f83a0`）。
  修复后用 `kuiper\runtime\Runtime` 引导的应用 `.env` 默认加载，
  无需再自行声明；未用 Runtime 引导（如 `kuiper\swoole\Application` 直连）的应用
  仍需自行声明。混版已验证：runtime 6.4/7.4 与 dotenv 6.4/7.4 四种组合
  （含 7.4 + 6.4 混版）解析均成功、`.env` 均正常加载。新增
  `runtime/tests/RuntimeDotenvTest.php` 锁住行为与 composer.json 契约。
  见 [M19 dotenv](docs/guide/migration-v0.9.4.md#m19-dotenv)
- **rpc**：RPC 语义层访问日志（`kuiper\rpc\server\middleware\AccessLog`）**默认启用**，
  记录每次 RPC 调用的业务成败（成功 / 业务失败 / 异常）到专用通道
  `rpc-access.log`（默认 `{application.logging.path}/rpc-access.log`），补上传输层
  access.log 看不到的「调用业务上成没成」——JSON-RPC 业务错误在 HTTP 层仍是 200。
  失败记录附带失败原因类型（`error_type`，取根因）与 JSON-RPC 错误码（`error_code`）；
  采样率 `application.rpc.log_sample_rate`（环境变量 `RPC_LOG_SAMPLE_RATE`）**只采样
  成功请求**，失败始终记录；总开关 `application.rpc.access_log_enabled`
  （环境变量 `RPC_ACCESS_LOG_ENABLED`，默认 `true`）可整体关停。
  两层日志的字段分工与高流量收敛建议见
  [RPC 服务端文档的访问日志章节](docs/modules/rpc/server.md)
- **web**：新增 `application.web.access_log_include_rpc` 配置（环境变量
  `WEB_ACCESS_LOG_INCLUDE_RPC`，默认 `true`），控制 RPC HTTP 请求
  （`POST /rpc`）是否计入访问日志

### Fixed

- **runtime**：修复项目无 `.env` 时开箱启动 Fatal——dotenv 提为
  `kuiper/runtime` 硬依赖（见上方 Added）后，`SymfonyRuntime` 对带 `project_dir`
  的选项无条件 `Dotenv::bootEnv()`，主文件与其 `.dist` 都缺失时直接抛
  `PathException`（`dotenv_extra_paths` 中不存在的文件同样抛错）；而 dotenv
  硬依赖前缺失 `.env` 是静默跳过，快速开始的步骤顺序（先启动、后建 `.env`）
  正好踩中（0.9.4-RC5 下游冒烟反馈）。`kuiper\runtime\Runtime` 现在在把选项
  交给 symfony/runtime 之前探测文件存在性：项目无 `.env`（含显式 `dotenv_path`
  与 `dotenv_extra_paths` 中不存在的条目）一律静默跳过，恢复旧行为；`.env`
  存在时照常加载（既有 `.env` 加载回归测试保持绿），`disable_dotenv: true`
  语义不变。见 [M19 dotenv](docs/guide/migration-v0.9.4.md#m19-dotenv)
- **rpc**：修复 RPC HTTP 请求不写入访问日志的问题——`POST /rpc` 经
  `MappedRequestHandler` 按 `rpc_path` 前缀分发后绕过 Slim 中间件栈
  （web 的 `AccessLog` 挂在那里），运维侧在 access.log 里看不到任何 RPC
  流量（0.9.4-RC4 下游冒烟反馈）。修复后 RPC 请求与 web 请求写入同一个
  access.log、同一种 CLF 格式，请求行里的路径（`/rpc`）天然区分；
  `application.web.access_log_include_rpc=false` 可关闭。
  注意 JSON-RPC 业务错误在 HTTP 层仍返回 200，RPC 成败看
  `kuiper\rpc\server\middleware\AccessLog` 写出的 rpc-access.log（现已默认启用，
  见上方 Added 条目）

## [v0.9.4-RC1] - 2026-12-02（预览版，未正式发布）

> **RC（预览）版本**：0.9 系列尚未正式发布——v0.9.0 ~ v0.9.3 都是 dev 快照，
> packagist 上 16 个子包只有 9 个提供了 v0.9.3，根包 `kuiper/kuiper` 从未发布过。
> 本次包含多处接口收紧，不适合以正式版号直接发布；先发 RC 让下游显式验证。
> `0.9.4-RC1` **满足 `^0.9`**（0.9 系列尚未正式发布，RC 与正式版同属 `^0.9`），
> 但 RC 本身是 non-stable，试用时仍需显式写版本号安装。
> 完整条目见 [v0.9.4-RC1 预览版说明](docs/guide/migration-v0.9.4.md)、
> [变更索引](docs/guide/breaking-changes.md) 与
> [版本兼容矩阵](docs/guide/compatibility.md)。

### Added

- **cache**：新增 `#[Cacheable]` 属性，被 `component_scan` 扫到的类名自动并入 Redis
  `allowed_classes` 白名单（`0cacdb67`）
- **cache**：`RedisDriver` 的 `allowed_classes` 白名单支持通配命名空间前缀
  （`App\Dto\*`），精确类名与通配可混用（`a91fff42`）
- **cache**：`FileDriver` 支持 `allowed_classes` 反序列化白名单（`ea67e709`）
- **cache**：新增 `SingleFlightCache` 单飞组件（防缓存击穿，`edc3337e`）、`AtomicCache`
  原子操作与 `TtlJitter`（`88da1236`）、跨进程失效广播与分组索引本地缓存可配置
  （`6b259615`）
- **di**：新增 `PureMetadataComponentInterface`，纯元数据组件跳过 bean 定义（`86d86724`）
- **db**：`Criteria` 新增 `getNamedBindValues()`，返回按列名键控的绑定值（`29e1e251`）
- **db**：`Criteria::orderBy()` 支持键值对形态（`985dc235`）
- **db**：支持 `aura/sqlquery 7.x`，解除 PHP 8.6 列的安装限制（`f7b4f47f`）
- **web**：新增 `application.web.trusted_proxies` 配置入口，支持 IP 与 CIDR 网段
  （`0fc43d3d`）
- **web**：新增 `application.web.trusted_proxy_hops` 配置（环境变量
  `WEB_TRUSTED_PROXY_HOPS`，默认 `1`），限制 `X-Forwarded-For` 可信链剥离层数
  （`541adc87`）
- **swoole**：新增 `PoolExecutor::withConnection()`，明确「借出—使用—归还」的作用域语义
  （`02801086`）
- **web**：新增 `FixedWindowRateLimiter`（`a6926049`）
- **http-client**：`HttpClientException` 增加状态码与响应访问器（`6572a166`）
- **web**：新增 `application.web.security.components`，安全组件可在装配期声明替换

### Changed

- **依赖**：symfony 组件约束收紧为 `^6.4 || ^7.4`（`b90e802b`、`4a7bd750`）——
  安全动机：`symfony/runtime` 受 `CVE-2024-50340`（及其补丁绕过 `CVE-2026-46626` /
  `CVE-2026-47767`）影响，`symfony/serializer` 受 5 个公告
  （`CVE-2026-133761`、`CVE-2026-133752`、`CVE-2026-121623`、`CVE-2026-122053`、
  `CVE-2026-118515`）影响；7.1 / 7.2 / 7.3 已 EOL 无补丁
- **依赖**：`aura/sqlquery` 放宽为 `^3.0 || ^7.0`（`f7b4f47f`），7.x 要求 PHP `^8.4`
- **依赖**：`kuiper/cache` 的 `predis/predis` 从硬依赖降为 `suggest`（`e053219c`）；
  `kuiper/serializer` 的 `cuyz/valinor` 降为 `suggest`（`17f8c4b7`）
- **依赖**：移除 `phpspec/prophecy-phpunit`，web 包测试迁移到 Mockery（`2d765b19`、
  `bbf320bf`）
- **web**：会话 Cookie 安全属性改为显式配置，缺省 `HttpOnly` + `SameSite=Lax`，
  `Secure` 按请求是否 https 自动决定，不再依赖 PHP 原生 session ini（`94da13bb`、
  `413c45e1`）
- **rpc**：服务端中间件配置键统一为复数 `middlewares`，迁移期兼容旧的单数 `middleware`
  （`cca97c7c`、`2767a9ca`）
- **db**：`Statement::set()` 适配 aura 7 的值参数类型收窄（`1b3990d4`）
- **db**：`StatementInterface` 的 `getStatement()` / `getBindValues()` 由 `@method` 注解
  升为真实接口方法，并新增 `getStartTime()`（`3dd22886`）——自定义实现类需补齐
- **db**：分片 `StrategyInterface` 新增 `getFields(): array`（`5e746435`）、
  `ClusterInterface` 新增 `getConnectionPool(int): ConnectionPoolInterface`
  （`03d12780`）——自定义实现类需补齐
- **db**：`DateTimeFactoryInterface` 新增 `dateToString(\DateTimeInterface): string`，
  日期格式知识收口到时间工厂（`90fbd99a`）；`DateConverter` 随之改用该方法
- **cache**：驱动选项键名统一为 snake_case（对外）/ camelCase（对内）（`914dac44`）
- **reflection**：`iterable&lt;T&gt;` 映射为 `ArrayType(T)`、`iterable&lt;K,V&gt;` 映射为 `MapType`
  （`243aa26f`）
- **logger**：日志级别别名大小写不敏感（`eeb91502`）
- **runtime**：`project_dir_var` 的语义回填只在旧版 `symfony/runtime` 启用（`488f179a`）
- **resilience**：`RATE_NA` 魔法值暴露为接口常量 `RATE_NOT_AVAILABLE`（`c22640cd`）
- **db**：`MetaModel` 契约补类型、写入 NULL 列值与命名异常统一（`81854d8d`）

### Deprecated

- **swoole**：`PoolHelper::call()` 弃用，改用 `PoolExecutor::withConnection()`
  （`02801086`）
- **web**：`SlidingWindowRateLimiter` 弃用，改用 `FixedWindowRateLimiter`（`a6926049`）
- **di**：`ComponentScanner::register()` 弃用（无等价公开扩展点，`1efc8846`）
- **helper**：`Arrays::toMap()` 弃用，改用 `Arrays::assoc()`（`3a401678`）
- **db**：`Connection::isRetryableError()` 弃用，改用 `ErrorCode::isRetryable()`
  （`dea46f02`）
- **rpc**：零引用 SPI 类标记 `@deprecated`（`0fc95a08`）
- **otel**：`Telemetry` 的 5 个投机性公共方法标记 `@deprecated`（`7da6ef47`）
- **di**：`ComponentTrait` 标记废弃（`30f470e7`）
- **cache**：`SwooleTableCache` 未用访问器标记 `@deprecated`（`f8c0cc81`）
- **resilience**：`maxWaitDurationInHalfOpenState` 配置项标记废弃（`db5f59fe`）

### Removed

- **db**：删除 `kuiper\db\converter\ObjectConverter`（与 `JsonObjectConverter` 重复，
  owner 批准，`7dd00942`）
- **db**：删除 `kuiper\db\event\BeforePersistEvent`、`AfterPersistEvent`、
  `AbstractPersistEvent`（从未被派发，owner 批准，`3d201b5f`）
- **db**：删除 `kuiper\db\sharding\ConnectionFactoryInterface`（零接线点，owner 批准，
  `b403ab09`）
- **serializer**：删除 0 字节空文件 `ObjectTransformer.php`（`fe4dc185`）

### Fixed

- **db**：`AbstractCrudRepository` 的三处跨数据库兼容问题（`de4e1092`）；`PrimitiveConverter`
  注册类名键使 `#[Convert]` 标注可用（`3dc22920`）；`RawClause` 占位符计数跳过引号内
  字面量（`22806dab`）；`Column::setValue` 按 `allowsNull` 收窄（`1e83f638`）；
  `Sort::of` 对 `direction` 做白名单校验（`138227c7`）；`batchInsert` 拒绝显式 id 与自增
  id 混合的实体（`d91c0b59`）；`batchUpdate` 改走 `doExecute`，执行失败不再静默成功
  （`2325a855`）；`MetaModel` 未知列名抛可定位的 `InvalidArgumentException`
  （`dc858057`）；补 SQLSTATE → 领域异常翻译（`b4af0208`）；`Criteria` 的 `IN` 条件为
  非数组 / 空数组时显式拒绝（`d233b040`）；分片键数组条件不再静默取首元素路由
  （`5e746435`）；`MonthlyRule` 分片路由使用固定时区（`f64832ee`）
- **cache**：`RedisDriver` 读取路径检测 `__PHP_Incomplete_Class` 按 miss 处理
  （`88d9444a`）；`delete()` 不存在的键返回 `true` 对齐 PSR-16 契约（`a8e34a0d`）；
  永久条目改用不带 `EX` 的 `SET` 写入并记录写失败日志（`b32e1436`）；`Ephemeral` 容量
  触顶不再多存 1 条（`986510ea`）；`Ephemeral` 对未知选项显式抛
  `InvalidArgumentException`（`e311e2d8`）；`FileDriver` payload 改用 `serialize`，
  修复类型丢失与二进制写入失败（`90f34d83`）；`ChainedCache` 向调用方传播底层写失败
  （`a5361ea2`）；`CacheItem::expiresAfter` 改抛包内 `InvalidArgumentException`
  （`3937cede`）；`deleteItem` 改为精确删除，修复 Ephemeral 前缀误删（`58b22ef9`）；
  `AbstractDriver` 提供 `delete()` 默认实现，避免接口扩展破坏存量驱动（`7fbd48b6`）；
  `__PHP_Incomplete_Class` 检测覆盖嵌套在数组与对象属性里的实例，三个驱动语义一致，
  命中即按 miss 处理并清除损坏条目（`e5b724cc`）；`FileDriver` 读路径的反序列化异常
  （含 `__wakeup()` 抛出的 `\Throwable`）按 miss 处理，不再打挂请求（`80222905`）；
  对 `kuiper/di` 的依赖约束抬到 `^0.9.4@RC`，避免跨包接口缺失导致 Fatal（`c9d8d81e`）
- **web**：可信代理下客户端 IP 从右向左解析并放开限流键私网过滤（`94bdcb23`）；
  限流计数器递增加互斥锁消除并发丢计数（`7ec2dff6`）；限流键不再信任客户端可控的
  `X-Forwarded-For`（`a5deeb48`）；会话数据哈希改为键序无关的稳定序列化（`456b7823`）；
  错误页内容协商对 `Accept` 每段做 `trim`（`29413ed3`）；`AccessLog` 捕获 `Throwable`
  记录访问日志（`47f0ea32`）；控制器 `json()` 使用 `JSON_THROW_ON_ERROR`（`5c6a10a8`）；
  `SecurityContext` 组件缓存改存 `WeakReference`，切断 value→session 强引用链，
  修复 Swoole 常驻进程每请求泄漏会话与组件实例（`ff463999`）
- **rpc**：`HttpJsonRpcCodec` 删除死代码并拒绝缺失 endpoint，不再回退本机 8080
  （`b25b3da1`）；`Endpoint::fromAddress` 用 `strrpos` 解析地址，兼容 IPv6（`18d6baab`）；
  DNS 服务发现默认协议改为 `http`（`fb5150a8`、`6bb18d63`）；`CircuitBreaker` 仅传输层
  异常计熔断（`6de4ef34`）；限流标识缺失时 fail-open 并告警，不再共享 global 令牌桶
  （`11055324`）；代理类名掺入接口全限定名摘要避免同名冲突（`cd198602`）；代理生成保留
  参数默认值 / variadic / 联合返回类型（`51a6eed7`）
- **swoole**：代理生成器把 `self` / `parent` 参数与返回类型解析为声明类名
  （`8818774b`、`5cfbe2ce`）；代理生成器正确处理 `final` 类 / 方法、`readonly` 类与
  `never` 返回类型（`7bf947eb`）；代理生成器保留 `static` 返回类型的可空性，
  `?static` 不再退化为 `static`（源方法返回 `null` 时不再 `TypeError`，
  `365f3437`）；代理生成器生成期校验抽象类与 `final` 构造 / 析构并抛
  `InvalidArgumentException`，校验前移到读取代理缓存之前（缓存命中路径不再绕过，
  `0bdb3b0c`）；连接池装配判据统一为 `Coroutine::isEnabled()`
  （`d40e2ab2`）；归还连接时显式传 push 超时并处理失败，消除死锁与静默丢失
  （`238be89c`）；`discard` 时关闭底层连接，修复长驻 worker 资源泄漏（`0481ad24`）；
  `PoolConfig` 未知选项与类型不匹配显式抛异常、选项解析与校验统一为单一规格表
  （`281010cb`、`fec170a0`）
- **serializer**：类型校验改为闭包组合，修复联合类型白名单误杀与未鉴权代码执行
  （`5bb196ba`）；`isValidFallback` composite 成员递归豁免（`c700711f`）；类型验证器补
  `NullType` 分支，含 `null` 的联合类型不再恒真（`b1bada10`）；暖缓存元数据重建用
  `newInstanceWithoutConstructor`，`readonly` 不再抛 `\Error`（`07d47bd9`）；JSON 错误统一
  抛 `MalformedJsonException`（`75147a7b`）；枚举反序列化非法输入抛
  `UnexpectedValueException`（`06bfcffc`）
- **reflection**：`ReflectionException` 基类继承 `RuntimeException`（`eadab2e8`）；
  `UseStatementCache` 构造时透传 logger，解析失败告警不再被吞（`bfb7cb3d`）；
  `MapType` 注册过滤器（`71313d42`）；`ClassMetadata` 缓存键改 `sha256`，修复类名碰撞
  （`42f05dbf`）；泛型类型 `list` / `iterable` / `non-empty-array` 不再静默降级为 `mixed`
  （`f654e6a6`）
- **di**：用户 `addDefinitions` 定义的优先级高于框架内部定义（`12d85c15`）；两个组件实现
  同一接口时显式报错而非静默覆盖（`0c0c07d7`）；`hasDefinition` 同时遍历
  `internalSources`（`44ecde01`）；组件扫描排除命名空间改用带边界的前缀匹配（`288b7fbb`）
- **http-client**：响应解析与传输错误契约收紧（`67a127e3`）；`void` / `never` 返回类型
  不再因空响应体抛异常（`6c284936`）；代理类名碰撞时快速失败（`66f8119e`）
- **resilience**：Redis 读写路径补齐 fail-fast 检查（`cf6624c4`）；半开配额改为原子消费
  （`f2a7901e`）；内置指数退避不再忽略配置的 `max_interval`（`3bc93111`）；工厂配置的
  未知键与非法值不再静默忽略（`4a494d0b`）；OPEN 等待时长跨状态恢复时保留 attempts，
  `StateStore` 新增 `getAttempts()` / `setAttempts()`（`527ca314`）、`Counter` 新增
  `tryConsume()`（`f2a7901e`）——自定义实现类需补齐
- **runtime**：自动装配缓存目录不可写时回退 uid 隔离的临时目录（`2b52bd17`）；
  回退缓存按项目隔离（文件名带项目目录哈希，避免同一 uid 下多个应用互相读到
  对方的配置类清单），目录权限只在新建时收紧、不动既有共享目录（`05f30398`）；
  `project_dir` 缺失时抛出可读错误（`799ccc7f`）；`COMPONENT_SCAN_CACHE` 环境变量改用
  `env_bool` 并校验缓存类型（`2e5d3b9c`）
- **event**：统一空事件名与命名分发的校验语义（`dc1b38a7`）
- **logger**：`LoggerConfiguration` 路径校验与处理器 / 格式化器修复（`f2b73d0f`）；
  `LoggerFactory` 配置校验与级别解析统一走 Monolog `Level`（`29df128f`）
- **helper**：`Config` 占位符自引用 / 循环引用时抛异常而非挂死（`99757a93`）；
  `Text::stringify` 统一字符串化（`38d46728`）

### Security

- **cache**：Redis 驱动的 `allowed_classes` 缺省值由 `true` 收紧为 `false`（`d633bdf4`），
  白名单外的对象按 miss 处理并记录 warning
- **web**：会话 `unserialize` 禁止对象实例化（`991b89dc`），含对象的键被丢弃并告警而非抛
  `UnauthorizedException`（`098e8995`）
- **web**：生产环境强制禁用错误堆栈显示（`c529a356`）
- **web**：`PhpView` 校验模板路径，阻止目录穿越（`e9ed992f`）
- **web**：访问日志的 `cookies` extra 读取真实 Cookie 并对值脱敏（`b3d913dd`）；
  `remote_user` 日志字段不再泄漏 URI 密码（`0d6a7ea6`）
- **web**：限流键不再信任客户端可控的 `X-Forwarded-For`（`a5deeb48`）
- **web**：可信代理链剥离限制跳数（新增 `trusted_proxy_hops` 配置，缺省 `1`），
  可信网段覆盖大段私网时启动期告警——IP 限流键不再能借伪造的
  `X-Forwarded-For` 条目被完全伪造（`541adc87`）
- **db**：SQL 日志默认不再记录绑定参数明文（`ede59523`）
- **db**：`Sort::of` 对 `direction` 做白名单校验，堵住 `ORDER BY` 注入（`138227c7`）
- **cache**：`FileDriver` 缓存目录按 uid 隔离并收紧权限（`b1638e9c`）、校验属主并拒绝软链
  （`34b369a8`）
- **swoole**：代理缓存目录按用户隔离并校验归属，防止 `/tmp` 劫持 RCE（`e3fb98a8`）
- **rpc**：`SocketTcpTransporter` 校验响应帧长度上限（16MB，`48ea763c`）
- **runtime**：自动装配缓存移出 `/tmp` 并改用 JSON 存储（`9796ebb9`）
- **http-client**：组件环境变量不再从 `$_SERVER` 读取（`2ec69b47`）
- **reflection**：目录白名单按目录边界匹配，封堵共享前缀兄弟目录绕过（`9b958927`）
- **serializer**：异常 payload 封堵 `Serializable` 分支的 `file` / `line` 泄露
  （`ff0e88f6`）
- **rpc**：JWT 校验 `exp` 默认必需，修正 `leeway` 方向（`d9363228`）

### 文档

- 新增 db、runtime、http-client、helper、event、console 六个模块的文档页（`5e6bd8c5`、
  `8ddae9ab`、`5327966a`、`10e4e54d`、`598980ac`、`531a5bad`）
- 新增 cache 模块「使用最佳实践」与跨进程一致性文档（`15808dc6`、`f294fb0c`）
- 新增「示例工程」指南（v0.9.1）

## [v0.9.3] - 2026-12-01（dev 快照，未正式发布）

### Changed

- **依赖**：`ext-redis` 从硬依赖降为 `suggest`（关闭 TODO #8，`750634c4`）——
  Redis 缓存驱动改用 `predis/predis` 或按需安装扩展

### Fixed

- 修复 4 条高优先源码缺陷：db Criteria 丢失绑定值、web 路由中间件 priority 方向、
  RedisDriver 多段键碰撞、Swoole 6 TCP send 必崩（`aa466f22`）
- 修复 db 占位符 / 绑定的 3 条高优先缺陷：绑定值被强加 `:` 前缀、`where()` 多标量被丢弃、
  `batchUpdate` 混用两类占位符（`b95cc986`）
- 清理剩余 29 处中低优先缺陷，36 条缺陷全部清零（`51f8e818`）
- 修复最后 5 处遗留待决缺陷（`b3bf41c0`）

### Added

- 补齐各模块能力级测试缺口（+527 用例，`884a7aad`）
- 补 rpc 与 swoole 的能力级测试（+79 用例，`43c89653`）
- 用 SQLite 内存库覆盖 db 真实 SQL 路径（7 文件 / 119 用例，`cddd8b1c`）

## [v0.9.2] - 2026-12-01（dev 快照，未正式发布）

### Changed

- otel 变成纯 OpenTelemetry 封装，埋点归位到被观测包（`ea503994`）：
  db 包新增 `kuiper\db\otel\TraceDbQuery` 埋点，由
  `OTEL_ENABLED` + `OTEL_INSTRUMENTATION_DB_ENABLED` 两个开关控制
  （**取值必须严格等于小写 `true`** 才启用）

## [v0.9.1] - 2026-11-30（dev 快照，未正式发布）

### Added

- 新增 API 文档生成脚本（`95afdda5`）
- 新增「示例工程」指南，把文档代码块的可运行版本沉淀进文档站（`041ef2f8`）
- 补齐 resilience / cache / logger / db 测试并重写 web 集成测试（`30818928`）

### Changed

- 依赖去环——拆散包间的循环依赖（`aa160fea`）
- 文档站内容改写至 v0.9 monorepo 现状（`28ecd786`）
- README 安装说明改为按包安装（`a47e9124`）

### Fixed

- `release.sh` 支持在未变更的提交上补打新版本 tag（`9ed11489`）
- 修正示例工程跑出的 8 处文档与代码不符（`1dafb20b`）
- 仓库链接统一到 `kuiper-framework/kuiper`（`36958c14`）

### Removed

- 移除根 `TODO.md`（`8dd76a92`）

## [v0.9.0] - 2026-11-30（dev 快照，未正式发布）

> 本次是 monorepo 布局的首次发布：单包布局迁入 monorepo，按组件独立发包。
> 同时并入 v9 主线的代码，v0.8 → v0.9 的 API 变更详见
> [v0.8 → v0.9 迁移说明](docs/guide/migration-v0.9.md)。

### Added

- **monorepo**：将 v0.9 单包布局迁入 monorepo，以 `kuiper-v9` 为主线（`e2b1aedf`）
- **CI**：新增 split-release workflow，自动拆包发布（`1d16838f`）；修正 CI 拆包推送的
  git 远端改写规则（`d8bc2a7d`）与 paths 过滤（`9f7a90c7`）
- **工具**：新增 `Justfile` 统一开发任务入口（`5fded020`）；新增版本化 git hooks，
  提交前自动补 docreader 版权头（`c63969be`）；新增 `bin/sync-from-v9.sh`
- **依赖**：为各组件包补齐第三方依赖声明（`d4aef273`）

### Changed

- `composer.json` 按 schema 规范化并重写 json-fixer（`b02592c3`）
- `webmozart/assert` 约束放宽为 `^1.12 || ^2.0`（`83685206`）
- 文档站迁至 `kuiper-framework.github.io`（`0d62c2a5`、`2e379bf7`）

### Removed

- 移除 2023 年的旧 docsify 文档与 `mkdocs.yml` 及 v9 同步脚本（`0d62c2a5`、`dd052cab`）
- 移除已被 v0.9 取代的 v0.8 遗留包（`57c4f1ba`）

### 文档

- 重建 README（monorepo 布局与组件包说明，`38699877`）；重写 `CLAUDE.md`
  （`b00ba910`）；补充自动装配的实现位置与排查指引（`51108a56`）

## v0.9.0 之前

**未追溯。** 仓库中存在 `0.1.5`、`0.4.0` ~ `0.4.3`、`0.6.0` ~ `0.6.9`、`0.7.0`、
`0.7.1` 等历史 tag，但这些版本发布时**没有维护 changelog**，仓库中也没有对应的
发布说明文档，因此无法逐条核实其内容。本文件从 **v0.9.0** 起开始记录。

> 如需补齐 v0.9.0 之前的历史，可从各历史 tag 的 `git log` 重建，但那是一次独立的
> 考古工作，不在本次发布的范围内。

[Unreleased]: https://github.com/kuiper-framework/kuiper/compare/v0.9.4-RC1...HEAD
[v0.9.4-RC1]: https://github.com/kuiper-framework/kuiper/compare/v0.9.3...v0.9.4-RC1
[v0.9.3]: https://github.com/kuiper-framework/kuiper/compare/v0.9.2...v0.9.3
[v0.9.2]: https://github.com/kuiper-framework/kuiper/compare/v0.9.1...v0.9.2
[v0.9.1]: https://github.com/kuiper-framework/kuiper/compare/v0.9.0...v0.9.1
[v0.9.0]: https://github.com/kuiper-framework/kuiper/releases/tag/v0.9.0
