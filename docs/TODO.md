# TODO

<!--
格式约定：
- [ ] #<id>: **主题**（YYYY-MM-DD 姓名登记）：
- [x] #<id>: **主题**（YYYY-MM-DD 姓名登记；YYYY-MM-DD，姓名 执行）：

登记段用「日期 + 空格 + 姓名 + 登记」，执行段用「；日期 + 逗号 + 姓名 + 执行」。
未完成条目按登记日期倒序排列在「未完成」段，已完成条目移到「已完成」段。
-->

## 未完成



## 已完成
- [x] #53: **otel：logs.enabled 开启而 otel.enabled 关闭时真实容器 logger 装配失败**（2026-12-04 Ye Wenbin 登记；2026-12-04，Ye Wenbin 执行）：
  - 现状：LoggerConfiguration 只看 application.otel.logs.enabled 就自动挂
    'otel' handler；但 OtelConfiguration::loggerProvider 的 bean 条件是
    otel.enabled 与 otel.logs.enabled 双开——只开 logs.enabled 时
    OtelLogHandler 解析 LoggerProviderInterface 失败，真实容器
    get(LoggerInterface) 抛 InvalidDefinition，应用启动失败
    （monorepo 自动装配 + installed.json 场景实测复现）。
  - 需求：对齐两处判定（logger 挂载条件或 loggerProvider 条件二选一
    放宽/收紧），配置不一致时给出明确报错信息；补回归测试。
  - 实现（信号开关解耦，方案 A）：logs 信号独立于总开关——loggerProvider /
    otelLogHandler 两个 Bean 的条件只认 application.otel.logs.enabled（去掉
    otel.enabled 条件）；Telemetry 只在 logs-only 组合下创建 LoggerProvider
    （traces/metrics 不产生流量，isStarted() 仍为 false，isLogsEnabled()
    单独判 logs）；flushTelemetryOnRequest Bean 去条件（监听器仍只在有信号
    开启时挂 application.listeners，全关零开销）。任一信号开启即要求
    service_name（logs-only 缺省抛可读 OtelException）。logger 侧显式声明
    `['type' => 'otel']` 对齐为同一开关：只声明不开开关改为启动期可读报错
    （该组合此前同样是裸 InvalidDefinition，无存量可用配置受影响）。
    traces/metrics 既有语义不变（总开关关闭时其单独开关不生效）。
  - 测试：新增 otel/tests/OtelSignalCombinationTest.php 组合矩阵（双开/仅
    logs/仅 traces/全关，真实容器 LoggerConfiguration + OtelConfiguration
    断言 get(LoggerInterface)、handler 挂载、Provider/Metrics Bean 与
    Telemetry 标志）；logger/tests/LoggerOtelHandlerTest.php 补显式声明
    不一致报错用例。otel 154 / logger 174 / runtime 72 单测全绿，phpstan
    level 9、composer-json-fixer --check、php-cs-fixer 通过。
  - 文档：docs/modules/otel/configuration.md 新增「信号开关组合」章节
    （矩阵表 + 组合规则 + 仅 logs 示例），OTEL_ENABLED / OTEL_LOGS_ENABLED /
    OTEL_SERVICE_NAME 行更新；docs/modules/otel/index.md 导语与冲刷监听器
    描述同步（原「只做 metrics + trace、不接入 OTel logs」的表述已过时）。
- [x] #52: **runtime：启用 otel logs 后 component-scan 临时容器构建失败刷 stderr 噪音**（2026-12-04 Ye Wenbin 登记；2026-12-04，Ye Wenbin 执行）：
  - 现状：Runtime::createComponentScanLogger() 的临时容器只装
    LoggerConfiguration；logger 配置含 'otel' handler 时
    OtelLogHandler 构造依赖 OtelConfiguration 的 bean，临时容器没有
    → 构建失败 → error_log('Cannot create component scan logger: …')
    每次启动刷一条 stderr（功能降级为 null 不受阻，ip-server-client
    otel 演示实测）。
  - 实现：临时容器改用剥离 otel handler 的配置副本（新增
    Runtime::createScanLoggerConfig()）：application.otel.logs.enabled
    置 false + root logger handlers 过滤 'type' => 'otel' 条目，
    component-scan 日志（启动期调试输出）退化为文件/控制台，无需镜像
    到 OTel；runtime 不依赖 otel 包，只按配置形状过滤。Config::clone
    会共享嵌套子 Config 对象（set 穿透原配置），故用 toArray() +
    Config::create() 重建隔离副本。真实容器有完整自动装配，用户配置
    错误仍会在真实容器构建时如实报错。
  - 取舍：未采用「临时容器补装 OtelConfiguration」——会给临时容器引入
    完整 otel 栈构建（临时 LoggerProvider/Exporter 与真实容器双实例、
    flush 生命周期纠缠），且 runtime 拆包仓需类引用防御；未采用
    「logger handler 装配失败降级跳过」——静默丢弃显式配置的 handler
    违反「配置错误必须暴露」原则，影响正常装配路径。长期方案
    （LoggerConfiguration 提供不依赖容器的静态工厂，涉及 logger 包公共
    API）保留原注释，建议单独立项。
  - 验证：新增 runtime/tests/ComponentScanLoggerTest（显式 'otel'
    handler、otel.logs.enabled 自动挂载、无 otel 场景三例，ini
    error_log 捕获断言无 stderr，撤修复反证用例有效）；端到端验证
    真实容器（otel 双开）root logger 仍完整挂载 OtelLogHandler；
    runtime 72 / logger 173 / otel 149 全量单测通过（跳过项均为
    环境相关）；phpstan level 9 无告警，composer-json-fixer --check、
    php-cs-fixer 通过。
  - 顺带发现：otel.enabled 与 otel.logs.enabled 配置不一致时真实容器
    logger 装配失败，已登记 #53。
- [x] #47: **otel：logs 信号——monolog OtelLogHandler + OTLP 导出**（2026-12-04 Ye Wenbin 登记；2026-12-04，Ye Wenbin 执行）：
  - 现状：kuiper/otel 覆盖 traces/metrics，缺 logs 信号；依赖面已具备
    （sdk ^1.18 自带 Logs 信号：LoggerProvider/BatchLogRecordProcessor/
    PsrSeverityMapper；exporter-otlp ^1.6 自带 LogsExporter/LogsConverter），
    kuiper/logger 本为 monolog ^3.0 底座，handler 以 class+constructor
    配置装配，OtlpExporterFactory 已有 Transport 抽象（Signals 分支）。
  - 实现：otel 包新增 `log\OtelLogHandler`（monolog → OTel LogRecord：级别
    映射复用 SDK 的 PsrSeverityMapper，body=格式化消息，attributes=
    log.channel/log.context/log.extra 摘要，当前 span 挂 Context 由 SDK
    导出为 trace_id/span_id/trace_flags，导出异常一律吞掉，默认 warning）；
    OtlpExporterFactory 增 createLogsExporter()（端点自动补 /v1/logs）；
    ProviderFactory 增 createLoggerProvider()（BatchLogRecordProcessor，
    SDK 默认批量与调度参数）；Telemetry 持有 logs provider，flush() 与
    shutdown() 一并冲刷；新增 application.otel.logs.enabled/level 配置
    （环境变量 OTEL_LOGS_ENABLED / OTEL_LOGS_LEVEL）。
    logger 包新增 root logger 的 'otel' handler 类型：按类名字符串装配、
    容器实例化——handler 类放 otel 包，避免 logger（L1）反向依赖 otel（L4）
    破坏包依赖分层（kuiper/otel 在 logger 包只是 suggest）。
  - 验证：handler 单测 16 例（severity 映射、attributes/context 注入、
    export 异常不抛、level 过滤、协程守卫用例）+ logs provider 与
    flush/shutdown 链路单测 + logger 装配单测；otel/logger/di 三包全量
    单测通过（134/173/127），phpstan 无告警，composer-json-fixer --check
    通过。
  - 遗留：协程 Transport（改用 kuiper/swoole 的协程 HTTP 客户端）与协程内
    OTel Context 隔离列为二期，已记入 docs/modules/otel/configuration.md。
- [x] #17: **添加 SECURITY.md 漏洞报告政策**（2026-12-04 Ye Wenbin 登记；2026-12-04，Ye Wenbin 执行）：
  - 现状：仓库根无 SECURITY.md，无漏洞报告渠道说明。
  - 需求：补 SECURITY.md（报告渠道、响应流程、支持版本矩阵
    ——与 compatibility.md 的版本支持表保持一致）。

- [x] #34: **docs：拆包仓 README 链接改文档站绝对 URL**（2026-12-04 Ye Wenbin 登记；2026-12-04，Ye Wenbin 执行）：
  - 现状：16 个拆包仓 README 的 `../docs/modules/<name>/` 相对链接在
    拆包仓 404（拆包子树无 docs/ 目录，已实测确认）。
  - 需求：改为文档站绝对链接（kuiper-framework.github.io/modules/<name>/），
    monorepo 改完随下次 Split & Release 同步到拆包仓。

- [x] #36: **docs：可观测性迁移指南（kuiper/metrics + tracing-client → otel）**（2026-12-04 Ye Wenbin 登记；2026-12-04，Ye Wenbin 执行）：
  - 现状：0.8 的 kuiper/metrics、tracing-client 在 0.9 由内置 otel 取代
    （拆包 org 仍留 0.8 版本仓）；otel 的 Telemetry 迁移对照表已有雏形
    （docs/modules/otel/configuration.md）。
  - 需求：扩展为完整迁移指南（admin-center 这类 0.8 依赖 tracing-client
    的服务升级时的实际路径）。

- [x] #37: **docs：CONTRIBUTING.md / 开发者文档汇总**（2026-12-04 Ye Wenbin 登记；2026-12-04，Ye Wenbin 执行）：
  - 现状：开发流程散在 CLAUDE.md、Justfile、各 review 报告：本地环境、
    just 命令、分支约定、拆包机制、发版流程（helm/chart 依赖、
    k8s-config-* 配置）、基准怎么跑——无一处完整记载。
  - 需求：汇总成 CONTRIBUTING.md（含 AI worker 协作约定）。

- [x] #38: **docs：API 参考文档（phpDocumentor）**（2026-12-04 Ye Wenbin 登记；2026-12-04，Ye Wenbin 执行）：
  - 现状：站点无类/方法级 API 参考。
  - 需求：phpDocumentor 生成静态 API docs 部署到站点 /api/ 路径
    （与 Deploy Docs 流程整合），工程投入需 owner 判断。

- [x] #40: **docs：0.8 旧文档去向**（2026-12-04 Ye Wenbin 登记；2026-12-04，Ye Wenbin 执行）：
  - 现状：dev 一大堆 kuiper 0.8 服务，0.8 无任何文档可看（旧文档在已
    archive 的 wenbinye/kuiper 仓）。
  - 需求：评估 0.8 文档归档到站点 /legacy/ 路径，或至少站首页加
    「0.8 文档在旧仓」指引。低成本。

- [x] #14: **cache 原子 RMW / compare-and-set 扩展方法；附带 TTL jitter 备注**（2026-12-02 Ye Wenbin 登记；2026-12-02，Ye Wenbin 执行）：
  - 现状：PSR-16 无 CAS/原子读改写接口，多进程 get→改→set 丢更新；实测
    8 进程 × 50 次丢更新 76-79%（3 次连跑 76.2/77.5/78.8%，稳定可重复）
  - 实测证据：`CacheConcurrencyIntegrationTest::testConcurrentReadModifyWriteLosesUpdatesWithoutLock`
    （现状固化；引入 CAS 后可加「无丢失」断言）
  - 备注：批量同 TTL 过期无 jitter 机制（雪崩风险），可在实现时一并考虑
    （现有 MultiLevelCacheTest 有应用层 RandomTTL 示例，框架层不强制）
  - 实现（commit 88da1236）：AtomicCache（Lua compareAndSet / INCRBY+EXPIRE
    原子计数，键空间与 PSR-16 独立）与 TtlJitter（±ratio TTL 抖动防雪崩）。
    实测：8 进程 × 50 次 increment 与 CAS 循环零丢失（对照 PSR-16 裸路径
    丢更新 66-79%）
  - 测试：tests/integration/cache/CacheConcurrencyIntegrationTest.php 已翻转为
    新保证断言（广播快速失效 / 单飞回源 1 次 / increment 与 CAS 零丢失），
    PSR-16 裸路径对照用例保留

- [x] #13: **cache 单飞/防击穿 API（如 getOrCreate(key, ttl, callable)，SETNX 占位 + 双检）**（2026-12-02 Ye Wenbin 登记；2026-12-02，Ye Wenbin 执行）：
  - 现状：cache 层无任何 mutex / SETNX / Lua / 单飞机制，热点 key 过期瞬间
    所有并发进程都 miss 并各自回填（后端请求数 = 进程数，击穿）
  - 实测证据：`CacheConcurrencyIntegrationTest::testExpiryHerdHasNoSingleFlight`
    （回填计数器 = 8 进程，固化现状；引入单飞后该断言应改为 <= workers）
  - 待定：API 形态（CacheInterface 扩展方法 vs 独立 helper 类）实现时决策
  - 实现（commit edc3337e）：实现 SingleFlightCache（PSR-16 decorator）：SETNX 占位 + 双检 + 等待重读，占位锁自带 TTL 防死锁，Lua 比对 token 释放锁，超时兜底自己回源；无 ext-redis 时降级为无单飞的 get→produce→set。实测：8 进程并发回源从 8 次降为 1 次
  - 测试：tests/integration/cache/CacheConcurrencyIntegrationTest.php 已翻转为新保证断言
    （广播快速失效 / 单飞回源 1 次 / increment 与 CAS 零丢失），PSR-16 裸路径对照用例保留

- [x] #12: **cache 跨进程失效广播（Redis pub/sub）或分组版本号本地缓存 TTL 可配置**（2026-12-02 Ye Wenbin 登记；2026-12-02，Ye Wenbin 执行）：
  - 现状：ChainedCache / Composite 均无跨进程失效通知；RedisDriver 的分组索引
    版本号缓存在进程本地 `ArrayCache`（100 秒 TTL，`RedisDriver::setOptions()`），
    `clear()` 只清本进程副本——其它进程最长 100 秒内仍用旧版本号拼键读到已失效
    数据；进程 B `delete()` 后进程 A 的 ChainedCache L1 也命中旧值（窗口 = L1 TTL，
    默认 60 秒）；group clear 与并发写非线性化（写进程用旧版本号拼键会写进失效版本）
  - 实测证据：`tests/integration/cache/CacheConcurrencyIntegrationTest.php` 的
    `testCrossProcessStaleReadWindowInChainedCache` /
    `testCrossProcessStaleGroupIndexWindowInRedisDriver` /
    `testConcurrentGroupClearVersusWriteEndsConsistent`（这些用例固化现状语义，
    引入失效广播后需同步更新断言）
  - 待定：pub/sub 广播（强一致，性能代价）与本地缓存 TTL 可配置（秒级/关闭，
    性能换一致性）两个方向由实现时决策
  - 实现（commit 6b259615）：实现 kuiper\\cache\\invalidation 失效广播组件（Broadcaster/Subscriber/LocalInvalidationInterface，pub/sub at-most-once 语义 + 本地 TTL 兜底互补，断线指数退避重连不阻塞读写）；RedisDriver 分组索引本地缓存 TTL 可配置（index_cache_ttl，默认 100 秒收紧到 1 秒，0=禁用）并新增 invalidateLocalGroupIndex()；写/删路径绕过索引本地缓存直读（group clear 与并发写的非线性窗口缩到 RTT 级）。实测：广播后订阅进程本地 L1 快速失效、组索引热进程重读 miss
  - 测试：tests/integration/cache/CacheConcurrencyIntegrationTest.php 已翻转为新保证断言
    （广播快速失效 / 单飞回源 1 次 / increment 与 CAS 零丢失），PSR-16 裸路径对照用例保留


- [x] #1: **适配 v0.8 遗留包到 v0.9 并纳入全量测试**（2026-11-30 Ye Wenbin 登记；2026-11-30，Ye Wenbin 执行）：
  - 结论：确认 jsonrpc、tracing-client、metrics、rpc-registry、tars 五个包已废弃
    （功能分别由 v0.9 的 rpc 包 codec、otel 包、rpc 包 service discovery 内化），
    迁移的 16 个包对它们零引用，直接 `git rm` 删除并同步全部配置引用，
    require-dev 一并清理只为废弃包存在的依赖（opentracing、net_dns2、statsd、
    symfony/validator）；顺带修正根 composer.json 的 extra 结构
    （此前 configuration 少了 kuiper 一层，会导致自动装配清单失效）
- [x] #2: **补齐 resilience middleware 测试（Retry/CircuitBreaker 零测试）**（2026-11-30 Ye Wenbin 登记；2026-11-30，Ye Wenbin 执行）：
  - 新增 `resilience/tests/middleware/RetryTest.php`（4 用例：服务名::方法名寻址、
    非响应返回、异常透传、与真实 RetryFactoryImpl 组合重试）与
    `CircuitBreakerTest.php`（3 用例：按服务名寻址、非响应返回、连续失败开路后拒绝）
- [x] #4: **补 web 路由全链路测试（Slim App 端到端）**（2026-11-30 Ye Wenbin 登记；2026-11-30，Ye Wenbin 执行）：
  - 新增 `web/tests/SlimRoutingIntegrationTest.php`（6 用例）：真实 Slim App +
    AttributeProcessor + ControllerInvocationStrategy，覆盖 GET 路径参数、POST、
    404/405/500 与 process() 幂等
- [x] #5: **补 cache stash 驱动测试（RedisDriver/FileDriver/Composite 零测试）**（2026-11-30 Ye Wenbin 登记；2026-11-30，Ye Wenbin 执行）：
  - 新增 `cache/tests/stash/driver/FileDriverTest.php`（7 用例：往返、缺失、过期清理、
    损坏文件、版本不匹配、clear/purge 语义）与 `CompositeTest.php`（6 用例：校验、
    多级读取回填、全驱动写入、clear/purge）；purge 语义按 stash 契约锁定为
    「维护性清理，只删过期条目」。RedisDriver 需真实 Redis，未覆盖
- [x] #6: **补 logger root handlers 兜底护栏测试**（2026-11-30 Ye Wenbin 登记；2026-11-30，Ye Wenbin 执行）：
  - 新增 `logger/tests/LoggerRootHandlersGuardTest.php`（6 用例）：root/loggers 配置
    非数组时安全回落、无 console 无 log_file 时 handlers 为空、handlers 为空时
    logger->info/error 不抛异常、无 path 或空 log_file 时跳过文件 handler
- [x] #7: **重写 tests/integration/web/ 的伪测试（实际 8 个文件）**（2026-11-30 Ye Wenbin 登记；2026-11-30，Ye Wenbin 执行）：
  - 全部改为真实 Slim App 全链路（新增 `fixtures/CreatesWebApp.php` trait 与真实
    控制器/中间件夹具）：IndexTest（HTTP 动词与查询参数）、ControllerTest
    （initialize 短路、null 返回）、RoutingTest（404/405/命名路由/多路径）、
    MiddlewareTest（认证短路、CORS、日志）、ErrorHandlingTest（500、出错后其他路由
    存活）、RequestResponseTest（查询/头部、响应状态、连续请求隔离）、ViewsTest
    （PhpView/TwigView 渲染与转义）、ViewAwareControllerTest（render）
- [x] #8: **解除 cache 的 ext-redis 硬依赖（降为 suggest）**（2026-11-30 Ye Wenbin 登记；2026-12-01，Ye Wenbin 执行）：
  - 现状：`cache/composer.json` 的 require 里写了 `"ext-redis": "*"`（硬依赖），
    形成 `kuiper/rpc → kuiper/runtime → kuiper/cache → ext-redis` 链。
    实测在没有 redis 扩展的环境里 `require kuiper/rpc` 与 `require kuiper/runtime`
    都直接解析失败：
    `kuiper/cache[v0.9.0 … v0.9.2] require ext-redis * -> disabled by your platform config`
    —— 也就是说只用 rpc/runtime 的消费方被迫安装 redis 扩展
  - 运行时事实：cache 侧只有 `cache/src/RedisFactory.php` 与 CacheConfiguration 的
    redis Bean 用到 `\Redis`，且 `CACHE_REDIS_ENABLED` 默认 `false`；
    纯 PHP 的 `predis/predis` 已经是硬依赖，可覆盖无扩展环境
  - 处理（2026-12-01）：cache 与根 kuiper/kuiper 的 `ext-redis` 均从 require 移到
    suggest（注明"启用 Redis 驱动时需要"），`RedisFactory` 的运行时探测不变；
    随 v0.9.3 发布。`db` 的 `ext-pdo` 为真依赖保留
- [x] #11: **serializer 的 cuyz/valinor 降为 suggest（可选序列化器）**（2026-12-01 Ye Wenbin 登记；2026-12-01，Ye Wenbin 执行）：
  - 处理：`serializer/composer.json` 的 `cuyz/valinor` 从 require 移到 suggest
    （注明"SERIALIZER_TYPE=valinor 时需要（默认 kuiper 序列化器不需要）"）
  - 条件装配：`SerializerConfiguration` 原本的类级 `#[ConditionalOnClass(MapperBuilder::class)]`
    已移除——它会让未装 valinor 时整个序列化配置（含默认 kuiper 序列化器）全部失效；
    改为方法级条件：`valinorMapperBuilder` 加 `#[ConditionalOnClass(MapperBuilder::class)]`，
    `valinorNormalizerBuilder` 加 `#[ConditionalOnClass(NormalizerBuilder::class)]`，
    `ValinorSerializerAdapter` 未装 valinor 时不注册
  - 可执行提示：`serializer()` 在 `SERIALIZER_TYPE=valinor` 但未安装 valinor 时抛
    `InvalidArgumentException`，提示 `composer require cuyz/valinor`，而不是容器解析失败
  - 验证：serializer 包 160 用例通过，PHPStan level 9 无错误
- [x] #9: **PSR-16 实现补键合法性校验（ArrayCache / SwooleTableCache / ChainedCache）**（2026-12-01 Ye Wenbin 登记；2026-12-01，Ye Wenbin 执行）：
  - 处理：三个 PSR-16 直接实现统一补齐与池层一致的键校验——
    `ArrayCache` 新增 `normalizeKey()`（键类型 string/int + `KeyValidator::assertValid()`）、
    `SwooleTableCache` 与 `ChainedCache` 的 get/set/delete/has 直接
    `KeyValidator::assertValid()`；非法键抛 `kuiper\cache\stash\InvalidArgumentException`
    （同时实现 PSR-6/PSR-16 异常接口）
  - 批量语义：`getMultiple` / `setMultiple` / `deleteMultiple` 均先整体校验再执行，
    任何一个键非法时整体失败、不部分生效（`SwooleTableCache` / `ChainedCache` 的
    setMultiple 静默跳过非字符串键的旧行为保留）
  - 测试：新增 cache/tests/Psr16KeyValidationTest.php（14 用例：三个实现的非法键
    get/set、批量方法不部分生效、合法键往返、PSR-6/PSR-16 双接口、整数键；
    SwooleTableCache 无扩展时自动跳过）
- [x] #10: **SimpleCache 键类型校验改抛 PSR-16 异常接口**（2026-12-01 Ye Wenbin 登记；2026-12-01，Ye Wenbin 执行）：
  - 处理：`SimpleCache` 三处原生 `\InvalidArgumentException` 全部改抛
    `kuiper\cache\stash\InvalidArgumentException`（继承原生且实现 PSR-6/PSR-16
    两个标记接口，现有 catch 原生异常的调用方不受影响）：
    `normalizeKeys()` 键类型、`setMultiple()` 键类型、`setMultiple()` 值容器类型
  - 测试：SimpleCacheTest 的 2 个类型断言升级为 PSR-16 接口断言，新增
    setMultiple 键类型（Generator 造 float 键）与值容器类型 2 个用例
- [x] #3: **补齐 db 包测试（109 源码 : 2 测试）**（2026-11-30 Ye Wenbin 登记；2026-12-01，Ye Wenbin 执行）：
  - 分批完成：CriteriaTest（13 用例）、QueryBuilderTest（7 用例）、
    SingleConnectionPoolTest（2 用例）；期间发现并修复 `Statement::orderBy`
    的列方向映射 bug（Aura 期望扁平字符串，原实现传映射导致生成
    `ORDER BY DESC` 这种缺列名的坏 SQL）
  - SQLite 内存库真实 SQL 路径（119 用例，7 文件）：Connection、Statement、
    QueryBuilder、AbstractCrudRepository（含自增主键）、TransactionManager、
    PooledTransactionManager——覆盖了原"需连接层 mock"的待补项
  - attribute 解析（11 用例）：新增 db/tests/attribute/DbAttributesTest.php，
    锁定 15 个实体属性的契约——类级/属性级 Target 标志、全部实现
    `kuiper\db\attribute\Attribute` 标记接口（Repository 例外，继承 di 的
    Service）、带参属性（Column/Table/Convert/GeneratedValue/NaturalId/
    Enumerated）的参数与默认值、注解读回（EntityFixture 实体）
  - 最终：db 包 452 用例全绿，全部 TODO 优先项（QueryBuilder/Criteria、
    AbstractCrudRepository、TransactionManager、attribute）均已覆盖


- [x] *CI 增加 composer audit 安全公告扫描**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行：
  - 现状：grep .github/workflows/*.yml 无任何 audit 步骤，依赖漏洞公告完全
    依赖人工（本轮各次 composer update 都是 worker 手跑 audit 才发现的）。
  - 需求：deps-weekly.yml（已在 v0.9 分支，需同步默认分支才能 cron 生效）
    增加 `composer audit` 步骤；主 CI 加观察式 audit（可先不阻断）。
  - 参考：deps-weekly.yml 已含失败自动开/更新 issue 的模式可复用。

- [x] *开启 GitHub 仓库安全功能（Dependabot / secret scanning / dependency review）**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行：
  - 现状：gh api repos/kuiper-framework/kuiper 实测三项均为 null（未开启）。
  - 需求：开启 vulnerability alerts、secret scanning、dependency review
    （gh api -X PUT repos/kuiper-framework/kuiper/vulnerability-alerts 等，
    需 owner 在 GitHub 设置层面确认授权）。

- [x] *第三方 GitHub Actions 改 SHA pinning**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行（13 处 uses 全部 pin 至 SHA，actionlint 零告警）：
  - 现状：全部 workflows 用 tag 引用（actions/checkout@v4、setup-node@v4、
    extractions/setup-just@v2、shivammathur/setup-php@v2），action 仓库被攻破时自动中毒。
  - 需求：改 commit SHA pinning + 注释保留版本号；配合 Dependabot（#16 开启后）
    可自动升级 SHA。权衡：维护成本略增。

- [x] *框架全面安全审计**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行（审计报告 docs/reviews/security-audit-2026-12-04.md：无高危，中危 2 项已文档化）：
  - 现状（已核实的点）：会话 HttpOnly 默认 true 已核；RPC 错误报文不泄漏
    file/line 已核；cache 序列化 allowed_classes 默认 false 已核；客户端
    log_params 默认关已核。未核的面：web 会话 secure/SameSite 属性、
    RPC 端点默认无认证（rpc/src/server/middleware/AuthenticationMiddleware.php
    存在但默认链不含——部署语义需文档显式写清「/rpc 挂载即暴露，须网关限制」）、
    SensitiveDataMaskingMiddleware 与客户端 JSONRPC_CLIENT_LOG_PARAMS 的组合
    语义、db 包其他 SQL 拼接面（Statement::set 文档已修）、ProxyGenerator eval
    输入来源、OIDC 端点、RPC 异常消息是否泄漏内部细节、WEB_ERROR_INCLUDE_STACKTRACE
    生产配置核查（dev configmap 为 always）。
  - 需求：只读审计产出报告，高危项另行立条目修复。

- [x] *量化 0.8 线的安全暴露面（0.8 lock 跑 composer audit）**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行：
  - 现状：dev 集群大量服务仍跑 kuiper 0.8.x（audit 报告
    /home/yewenbin/kuiper-dotenv-audit-20261203.md：develop 44 服务全 0.8.x）；
    0.8 依赖的 symfony 6.4 老版本与 0.9.4 收紧的安全下限（6.4.40/6.4.51/7.4.24，
    见 compatibility.md）是否覆盖 0.8 线未量化。
  - 需求：用 0.8 lock（如 winwin-ip 的 lock）跑 composer audit，输出漏洞清单
    与影响评级，为「0.8 服务升级到 0.9.4」的排期提供数据。

- [x] *治理记录：SPLIT_TOKEN 权限范围**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行：
  - 现状：Split & Release 使用的 org secret SPLIT_TOKEN 对 kuiper-framework
    全部仓库有 contents:write，作用域较宽。
  - 需求：不必改（既有架构），但在 tools/ci/split-repo/README.md 标注 token 权限
    范围与最小化建议（如后续可按仓单独建 token）。

- [x] *评估分支保护规则**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行：
  - 现状：v0.9 与默认分支无分支保护，tag/release 由维护者直接 push
    （单人维护 + worker 流程下实际风险低）。
  - 需求：评估是否需要保护规则（如禁止 force push、要求 CI 过）；若团队
    扩大再启用，先记录决策即可。

- [x] *audit-test-gaps 36 条缺陷状态重新盘点**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行：
  - 现状：docs/reviews/archive/audit-test-gaps-2026-12-01.md 列 36 条缺陷，
    归档时标注「大部分仍待决策」；12-01 至今的大量修复（两层日志、线兼容、
    死锁修复、零配置寻址、dotenv、skip 治理）可能顺带解决了其中一部分。
  - 需求：只读盘点，逐条对照当前 v0.9.4 代码产出「已修（附 commit）/
    仍开（优先级）/ 已过时」状态表，清出真实的剩余测试债务。

- [x] *服务器形态端到端测试矩阵（php -S / swoole / frankenphp）**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行（35 断言×3 形态全绿，含 swoole POST /rpc 回归断言）：
  - 现状：swoole 模式 POST /rpc 全 404 的 worker 重建缺陷（v0.9.4-RC4 已修，
    见 docs/reviews/fix-swoole-worker-rpc-404.md）只有真实起服务器才能抓到，
    单测/集成测试都覆盖不到 handler 链路差异。
  - 需求：CI 加端到端 job——同一组路由 fixture 分别用 php -S / swoole /
    frankenphp 起服务，断言路由、健康检查、错误页、访问日志行为一致。

- [x] *跨版本 RPC 互操作矩阵固化（minikube 资产脚本化）**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行（12/12 矩阵+版本一致性 4/4；1011402 透传新语义已按断言）：
  - 现状：v0.8 client × v0.9 server 的 4 组合互操作矩阵已手工验证两轮
    （REPORT.md / REPORT-ZC.md），但流程是手工的，不可重复。
  - 需求：把 client fixture + 双 server + 3 IP 矩阵固化成可重复脚本
    （与 #24 的端到端 job 可合并设计），防止未来协议层破坏。

- [x] #26: **拆包仓测试路径假设修复 + 拆包仓 CI apply 分批执行**（2026-12-04 Ye Wenbin 登记；2026-12-04，Ye Wenbin 执行）：
  - 现状：8/16 包的测试用 dirname(__DIR__, 2) 指向根 vendor（monorepo 路径
    假设），拆包仓独立跑必红；tools/ci/split-repo/apply.sh 模板已就绪未执行
    （13 包默认分支仍是 v0.6 旧结构默认隔离）。
  - 需求：先修 8 包路径假设（分批，console/otel/runtime 三个 v0.9 仓先行），
    再分批 apply 拆包仓 CI（apply 需 owner 批准后执行）。
  - 执行：路径假设修复扩至 10 包（统一 ClassLoader::getRegisteredLoaders()
    + 补 TestCase 导入缺口）；拆包仓 CI 改为**包内 .github/workflows/ci.yml**
    随 Split & Release 分发（apply 外挂方案会被子树推送抹除）——需
    SPLIT_TOKEN 具 workflow scope，owner 重新生成 token 后恢复（4f004ccc）。
    首跑暴露 11 个红仓（拆包后各包测试的跨包/工具依赖未在 require-dev
    声明、config.allow-plugins 缺失、跨包 trait 在 autoload-dev 不可下发），
    12 个 commit 修复（9 包补 require-dev、4 包补 allow-plugins、otel 包
    自备协程 trait、logger 用例加版本感知守卫）。
  - 结果：**16/16 拆包仓独立 CI 全绿**（di/event/helper/http-client/logger/
    rpc/runtime/serializer/swoole/web/console/cache/resilience/otel/db/
    reflection 各自 success），主仓 CI 与 Split & Release 同批 success。
  - 遗留：① logger 的 otel handler 用例在 kuiper/otel 含 logs 信号的版本
    发布前 skip（发布后自动恢复）；② di/reflection 因跨组件契约用例而
    require-dev 变重——是否把契约用例上移 monorepo 根 tests/ 留 owner 定；
    ③ swoole 仓 89 个恒 skip 用例需模板层加装扩展的 job（未改 workflow）。

- [x] *jsonrpc v0.9 测试补强**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行（jsonrpc v0.9 19/71 全绿，合入本地 v0.9 分支）：
  - 现状：kuiper-framework/jsonrpc v0.9 分支仅 10 tests——它承载 0.8/0.9
    线兼容（错误报文兼容、@extended 回显）的关键职责。
  - 需求：对齐错误报文双向兼容、codec 语义等场景补测试；依赖收敛
    ^0.9.4@RC → ^0.9.4（stable 已发布）。

- [x] *随机顺序/重复执行测试试点**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行：
  - 现状：web 模块注释自认「Application 是静态单例，容器只建一次」——
    测试间共享状态耦合风险高，从未验证过。
  - 需求：先在一个套件（建议 runtime 或 web）跑 --order-by=random --repeat=3
    试点暴露隐性耦合，稳定后加 CI 定期 job（非门禁）。

- [x] *覆盖率报告 job（PCOV，非门禁）**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行：
  - 现状：CI 全部 coverage: none，未测路径不可见。
  - 需求：加可选覆盖率 job（PCOV 快）产出报告（artifact 或本地配方），
    用于识别盲区，不做门禁。

- [x] *变异测试试点（Infection @ serializer 包）**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行：
  - 现状：从未做过变异测试，测试有效性（断言行为 vs 仅执行代码）无度量。
  - 需求：serializer 包试点（错误报文兼容刚改过它），产出 mutation score
    与幸存变异体分析，再决定是否推广。

- [x] *job-queue-server 本地测试环境（docker MySQL）**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行：
  - 现状：3 个测试因本地缺 ci schema（DB 表不存在）报错，CI 有 MySQL
    service 不受影响；已确认是环境问题非回归。
  - 需求：本地 docker 起一个 MySQL 并建 ci schema（表结构来自测试 fixture），
    或把 dbunit 初始化并入 composer test 前置。

- [x] #32: **benchmark 定期趋势 job（可选）**（2026-12-04 Ye Wenbin 登记；2026-12-04，Ye Wenbin 执行）：
  - 现状：tools/benchmarks/ 基线与 just bench / compare 已就绪（条目 204），
    但无定期趋势记录。
  - 需求：（可选）每周跑 just bench 写 results/ 并保留历史，观察趋势；
    非门禁。低优先。
  - 产出：bench-weekly.yml 每周一 UTC 05:00（与 deps-weekly 错峰）跑三条
    基准，快照以日期入库（results/<ISO 日期>.json，.gitignore 白名单），
    trend.php 与上一份快照周环比（±20% 标红 + step summary，非门禁，
    TREND_GATE 可切门禁）；run_all.php 加 --snapshot，顺修 compare.php/
    run_all.php 的全角标点吞变量名与 getopt 双冒号丢值两类既有 bug。
    合并进默认分支后 schedule 生效。

- [x] #33: **composer.lock 提交政策的决策与落地**（2026-12-04 Ye Wenbin 登记；2026-12-04，Ye Wenbin 执行）：
  - 现状：lock 被 gitignore、CI 每次 update 到最新（第三方发版可让 CI
    突然红）；deps-weekly 已落地；「提交 lock」方案的完整取舍分析已写
    （docs/reviews/ci-dependency-strategy-2026-12-03.md）。
  - 决策（2026-12-04）：**维持现状**——lock 不入库 + CI update +
    deps-weekly 兜底。理由（追新是框架核心价值/锁定掩盖上游破坏/
    deps-weekly 已兜底定期升级/提交 lock 维护成本大于收益）与重评
    触发条件见 docs/reviews/ci-dependency-strategy-2026-12-03.md
    「决策记录（2026-12-04）」。

- [x] *docs：CHANGELOG [Unreleased] → [0.9.4] 发布节**（2026-12-04 Ye Wenbin 登记）；2026-12-04，Ye Wenbin 执行：
  - 现状：CHANGELOG.md 的 RC 期条目全在 [Unreleased] 节，v0.9.4 已 tag
    但发布节未归档。
  - 需求：[Unreleased] 改为 [0.9.4] - 2026-12-04；安装指南的 stable 发布
    指引与 migration 的 tip 同步核对一遍。

- [x] #39: **docs：文档站版本化策略评估**（2026-12-04 Ye Wenbin 登记；2026-12-04，Ye Wenbin 执行）：
  - 现状：Deploy Docs 每次 push v0.9 全量覆盖站点——0.10 开发期文档
    变更会直接覆盖 stable 文档。
  - 需求：评估 stable/dev 分离（版本选择器）或冻结窗口约定，
    在 0.10 开发开始前定下来。
  - 产出：docs/reviews/docs-versioning-2026-12-04.md——四方案对比
    （冻结约定 / 双版本+选择器 / 拆站 / 快照式），推荐方案 D
    （快照式发布：触发改 `tags: ['v*']`，结构性关闭覆盖窗口），
    留 owner 决策；低成本部分已随分支落地（站首页版本状态提示、
    文档维护小节过时的 Sync Docs 描述修正、editLink 404 修复、
    README 版本行）。

- [x] #61: **task：DbQueue 复用的裸连接被 MySQL wait_timeout 掐断后 put 永久失败**（2026-12-07 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：`task/src/db/DbTaskConfiguration::createDbQueue` 给 DbQueue 注入
    容器级 `ConnectionInterface` bean（单例裸连接，非池化），首次 put 才
    建连；之后空闲超过 MySQL `wait_timeout`（本机 dev = 10s）即被服务端
    掐断，下一次 put 抛 ErrorException「Packets out of order」（PDO warning
    被全局错误处理器转异常，不是 PDOException——既不走
    `Connection::exec/query` 的 isRetryable 重连重试路径，bean 也不重建）
    → 投递方捕获后回退，**该进程后续所有 put 持续失败，重启才恢复**。
  - 复现（packagist-proxy O-1 调查，round2 S5 形态「登记静默降级到文件
    队列」的根因）：wait_timeout=10 的 MySQL，起服 4s 内登记 → 进队列 ✓；
    空闲 15s 后登记 → put 失败 → 此后每条登记全部回退（error 日志但
    连接不再自愈）。与进程形态无关（swoole worker / CLI 均中招）。
  - 影响：生产 wait_timeout 默认 28800 不易触发；低 wait_timeout 环境
    （dev / 共享实例）或低峰期长间隔必现，表现为「第一批任务进队列、
    之后全部静默回退到各应用自己的兜底路径」。
  - 修法方向（任一）：① DbQueue 连接断线自愈——捕获 2006/2013/
    「Packets out of order」后重连重试一次（与 Connection::exec 的
    isRetryable 语义对齐）；② DbQueue 改用池化连接（put 前 checkout
    新鲜连接）；③ 应用侧兜底：put 失败重建队列 bean（非框架侧）。
    补回归：空闲超时后 put 自动恢复。
  - 结果：**已修并合入本地 v0.9**——kuiper/db 新增 ErrorCode::isDisconnectError
    （2006/2013 + "Packets out of order" 消息兜底，覆盖 ErrorException），Connection/Statement
    断连判定升级（202022a9）；DbQueue 删除裸 PDO 缓存，withReconnect 编排「断连→disconnect→
    connectToDatabase 重建容器 bean 内部句柄→重试一次」，接口零变更（4219cb0b），全量只增零回归。
    仍留一条尾巴待下批：kuiper/db 连接包装层对「只告警不抛异常」的驱动仍缺局部
    set_error_handler 防御。

- [x] #43: **rpc：TarsHttpJsonRpcCodec::resolveErrorCode 对 PDOException 抛 TypeError**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：0.9.4 的 resolveErrorCode 期望 int 错误码，PDOException 的
    SQLSTATE 是 string code → TypeError，错误退化为 Internal error，
    错误码透传语义受损（common-services 迁移 metric-server 实测发现；
    job-queue-server 同版同 bug）。
  - 需求：resolveErrorCode 对非 int code 容错（保留可判别信息或按
    字符串透传），补 PDOException 路径回归测试。
  - 结果：resolveErrorCode 返回类型放宽 `int|string`——int 码路径一字不变；数字串
    （SQLSTATE '23000' 等）转 int，其余非空字符串原样透传保留可判别信息，空串兜底
    INTERNAL_ERROR，不再 TypeError 丢错误（ab2b68f4）。

- [x] #46: **serializer：CompositeType（union 类型）校验不回退**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：0.9 的 CompositeType 循环按宽松 isValid 选中首个 subtype
    （如 int）后交给严格 validator，失败即抛 TypeException 且**不回退**
    尝试其余 subtype（如 bool）——int|bool 这类 union 实际不可用，
    放宽 setter 签名、调整声明顺序均无效；下游只能业务层归一化
    （common-services 迁移 ad-server 实测：DB 存量布尔值抛
    "Value does not match type int"）。
  - 需求：union 分支校验失败时回退其余 subtype（或放宽 composite
    校验），补 union 类型回归测试。
  - 结果：Serializer 新增 toCompositeType 联合类型逐成员回退——宽松 isValid 只做预筛，
    严格校验失败回退其余成员，只吞类型不匹配（TypeException/UnexpectedValueException），
    全部失败仍抛（0bd475ea）。

- [x] #48: **rpc：RpcArgumentResolver 不反序列化标量/enum 参数（0.8 兼容回归）**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：0.8 服务端对每个参数调 denormalize（enum 参数的枚举名字符串
    可还原）；0.9 的 RpcArgumentResolver 只对数组值 denormalize，
    enum 字符串原样透传到 validator → -32602 "string given"——0.8
    调用方全部失败（tars-gen 0.7 生成的 servant 普遍带 enum 参数，
    common-services 迁移 login-center-server 实测，AuthType/AuthScope）。
  - 需求：RpcArgumentResolver 按方法签名对字符串参数做 enum 还原
    （先枚举名后 backing value，位置/命名参数），对齐 0.8 语义；
    下游可先以 EnumArgumentMiddleware 兼容层过渡
    （login-center-server 有现成实现可提炼）。
  - 结果：RpcArgumentResolver 按方法签名对字符串参数做 enum 还原（枚举名优先、
    backing value 兜底，位置/命名参数均覆盖），对齐 0.8 语义（e0f654b9）。

- [x] #50: **di：组件扫描重建 attribute 时 X::class 常量退化为含 '::class' 的字面量**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：0.9 组件扫描的静态分析重建 attribute 参数时，`X::class`
    常量变成字符串 "X::class"（含 '::class' 字面量），导致 handlers
    表等按类名解析的机制**静默失效**（不报错、行为缺失）——
    common-services 迁移 district-server 实测。
  - 需求：静态分析阶段把 ::class 常量还原为真实 FQCN；对无法解析的
    attribute 参数给出显式告警而非静默失效；补回归测试。
  - 结果：根因在 reflection 静态分析而非 di——ClassNodeVisitor 数组内 `::class` 还原
    真实 FQCN、self/static/parent::class 按当前类解析、无法静态求值的参数显式告警并
    拒绝假值（991e2caf）；di 侧 ComponentScanner 把 logger 接入 StaticClassAnalyzer 使
    告警走 di 既有通道（a2d513f0）。

- [x] #58: **rpc：异常无公共标记接口，宽 catch 的 handler 误吞连接失败**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：0.9 的 rpc 客户端异常（ConnectionException/RpcResponseException/
    TimedOutException/AuthenticationException 等）全部直接继承
    \RuntimeException，无 RPC 公共基类/标记接口——业务 handler 里宽 catch
    （如 catch (\RuntimeException) 区分业务错误）会把**传输层连接失败**
    一并吞掉当作业务错误处理（common-services 迁移 open-platform 实测：
    web 面 13/17 → 收窄重抛后 17/17 逐字一致）。
  - 需求：提供 RpcExceptionInterface（或公共基类）让业务可精确区分
    RPC 传输失败与业务异常；迁移指南写明「catch 面收窄」的适配方式
    （open-platform 的 RpcResponseException + ConnectionException 重抛
    是现成范例）。
  - 结果：新增 RpcExceptionInterface，rpc 客户端 10 个异常全部 implements（不改继承链），
    业务可精确区分传输失败与业务异常（29fdb61c）。

- [x] #60: **runtime：AutoConfigurationLoader::writeCache 临时文件裸 getmypid() 命名，同进程多线程争用**（2026-12-07 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：`runtime/src/AutoConfigurationLoader.php:356` 的
    `$tmpFile = $cacheFile.'.'.getmypid().'.tmp'`——FrankenPHP worker 模式
    同进程多线程下各线程 getmypid() 相同，并发冷启动/缓存重聚合时多线程
    写同一 tmp 路径后各自 rename/unlink 互相踩：strace 实证同名 .tmp 的
    open/rename 争用与 rename/unlink ENOENT（packagist-proxy #511 判定轮
    H7，frankenphp worker=4 与 worker=1 均复现）。
  - 影响：无功能性故障（读取端有损坏降级——json_decode 失败即重新聚合，
    缓存终态 VALID、无残留），最坏影响是启动多一次聚合开销；但违反
    「tmp 文件必须并发唯一」的既有约定（FileDriver 已修同款问题）。
  - 修法：对齐 `cache/src/stash/driver/FileDriver.php:249` 的既有修法——
    `$filePath.'.tmp.'.getmypid().'-'.bin2hex(random_bytes(8))`；补一条
    多线程/多次并发写不同 tmp 路径不冲突的断言（单进程内模拟线程交错
    即可）。
  - 结果：AutoConfigurationLoader::writeCache 临时文件在 pid 后补 random_bytes(8) 随机
    后缀（对齐 cache FileDriver 既有修法），FrankenPHP 同进程多线程不再同名互踩（a3577253）。

- [x] #62: **task：e2e 用例写死 monorepo 目录深度，拆包仓独立 CI 首跑会红**（2026-12-08 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：`task/.github/workflows/ci.yml` 已按 `tools/ci/split-repo/ci.yml.tmpl`
    原样下发（与其它 16 包同口径）。2026-12-08 本地模拟拆包仓 CI
    （包子树 + `git init -b v0.9` + 模板等价 install/require phpunit + 无 swoole
    形态）实测：e2e 用例（ProcessTaskE2eTest / BeanstalkPoolE2eTest）用
    `dirname(__DIR__, 3)` 定位仓库根，拆包仓里指到仓库上一级，`php -S` fixture
    找不到 `vendor/autoload_runtime.php`（与 README「首跑观察」记的其它包同类问题）。
    同批发现的另两处 composer 缺口（`task/composer.json` 缺
    `config.allow-plugins.symfony/runtime`、kuiper/db 只在 suggest 不在 require-dev
    导致 37 个 `Class "kuiper\db\Connection" not found`）已在 fix/task-ci-coverage 修掉。
  - 需求：e2e 改用 composer autoload 定位仓库根；属代码结构改动，另行处理。
  - 结果：task e2e 改用 composer 自动加载器定位 vendor 目录（新增 TaskE2eVendorDir
    帮助类 + 用例），monorepo 与拆包仓两种形态均成立（ab409193）。

- [x] #63: **split-release.yml 的 paths 触发清单缺 `task/**`**（2026-12-08 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：`.github/workflows/split-release.yml` 的 `on.push.paths` 仍列 16 个包，
    没有 `task/**`；`tools/bin/split.sh` 从根 composer.json 的 path repositories 推导
    包清单（已含 task），所以只要 workflow 被触发 task 仓就会跟着推，但**只改
    task 的提交不会触发 Split & Release**——task 拆包仓（含新加的包内 ci.yml）
    要等其它包或 composer.json 变更才更新。
  - 需求：paths 补 `task/**`；顺带核对 `tools/ci/split-repo/packages.txt` 与根
    composer.json 的 path 仓集合保持一致（已补 task，17 包）。
  - 结果：split-release.yml 的 on.push.paths 补 `task/**`，与 17 包集合一致（2cd89a19）。

- [x] #41: **otel：协程形态 CI 纳入（PoolFactoryInterface 缺 DI 绑定）**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：test.yml 协程步五包（logger/resilience/cache/rpc/swoole）之外，
    otel 包未纳入——RedisBeanInstrumentationTest 在协程形态暴露
    PoolFactoryInterface 无 DI 绑定（普通形态绿，与协程 hook 无关），
    workflow 注释标注「另列议题」。
  - 需求：补 DI 绑定（或协程形态的 PoolFactory 装配路径）后把 otel 纳入
    协程步，去掉「另列议题」注释。
  - 结果：PoolFactoryInterface 绑定此前已由 swoole PoolConfiguration 落地（232f4434）；
    本次把 otel/tests 纳入 test.yml 协程步并去掉「另列议题」注释（33a3c275）。

- [x] #42: **swoole：SwooleHttpRunner 暴露 package_max_length 配置面**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：0.9 的 SwooleHttpRunner 无 package_max_length 配置项，
    swoole 默认 2MB 请求体上限（0.8 时期 20MB）；下游有大请求体
    （如 image-server 图片上传）的服务迁移到 0.9 会被断连
    （common-services 迁移程序 image-server 实测发现）。
  - 需求：在 runner/HttpServerConfiguration 层补 package_max_length
    配置透传，并在迁移文档标注下游部署侧过渡方案。
  - 结果：SwooleHttpRunner 暴露 package_max_length 配置透传，默认值不动（swoole 默认）；
    迁移文档标注下游重设过渡方案（d547b45a）。事实修正：0.8 默认实为 10MB（10485760），
    非 20MB——TODO 原文口径有误，文档已按 10MB 写。实现点 SwooleHttpRunner 在 runtime 包。

- [x] #44: **swoole：SwooleHttpRunner 的 enable_coroutine 默认值与挂死可见性**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：0.9 的 SwooleHttpRunner 里 `enable_coroutine` 默认 false
    （`SWOOLE_ENABLE_COROUTINE` 未设时），onRequest 在 worker 同步执行；
    下游用协程客户端（Swoole\Coroutine\PostgreSQL 等）+ 连接池时
    直接挂死 worker（请求超时、无任何日志）——common-services 迁移
    hologres-server 实测定位（裸 server 对照实验，挂起链
    SingleConnectionPool → CoroutineAwareLock → PG::connect）。
  - 需求：评估默认值是否回归 true（swoole HTTP server 自身默认 true、
    0.8 Application 行为需核实），并在协程客户端被非协程上下文调用时
    给出显式告警日志；文档补 SWOOLE_ENABLE_COROUTINE 说明。
  - 结果：对照 origin/v0.8 实证默认 enable_coroutine=true，v0.9 恢复该默认（修复下游
    协程客户端+连接池挂死 worker，hologres-server 场景），显式关闭时启动一次性告警；
    文档补 SWOOLE_ENABLE_COROUTINE 说明（7e1577bf）。

- [x] #45: **web：同 priority 中间件执行顺序回归（0.9 与 0.8 相反）**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：0.9 的中间件收集序 method 级在前、排序后 array_reverse 再
    add（Slim 后进先出），同 priority 时 method 级 #[PreAuthorize] 会先
    于 class 级 #[Jwt] 执行——PreAuthorize 依赖 Jwt 设置的
    SecurityContext 身份，先执行则 JWT 校验永不运行、API 一律 401
    （0.8 无 reverse、class 级先执行）。common-services 迁移
    admin-support 冒烟实测复现，下游以显式 priority=0 绕开。
  - 需求：恢复 0.8 顺序语义（同 priority class 级先执行）或明确文档
    化新语义；补同 priority 组合的顺序回归测试。
  - 结果：同 priority 恢复 0.8 顺序语义——class 级先于 method 级执行（bb0b6daa），
    补同 priority 组合顺序回归测试；修下游 PreAuthorize 依赖 Jwt 身份被跳过导致的 401。

- [x] #49: **tests：e2e 三形态矩阵与跨版本互操作的 CI 化**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：tests/e2e/server-modes（php -S / swoole / frankenphp 三形态，
    35 断言）与 tests/e2e/interop（v0.8↔v0.9 跨版本矩阵）已脚本化、
    可重复执行并合入 v0.9（条目 228），但**未接入 CI workflow**——
    当时 worker 文件域明确不碰 .github/workflows。
  - 需求：评估 CI 化形态（建议至少做 workflow_dispatch 手动触发的最小集：
    三形态矩阵可在 ubuntu runner 上跑，frankenphp/caddy 与 interop 的
    minikube 多 IP 资产成本高，可按需保留人工触发），防止协议层与
    server-mode 行为回归。
  - 结果：新增 .github/workflows/e2e.yml（workflow_dispatch 手动触发，ubuntu 装 ext-swoole
    跑 php/swoole 两形态，本地实测 26/26）；frankenphp 与 interop 保留人工执行并同步
    README（2b65b2ef）。

- [x] #51: **web：未认证 401 默认转 302 跳 /login（API 场景语义变化）**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：0.9 kuiper/web 对未认证请求默认 302 跳 /login，而 /login
    路由通常不存在（API 形态服务），与 0.8 的 401 行为不一致——
    common-services 迁移 district-server 实测，需自建 #[ErrorHandler]
    才能保持 401。
  - 需求：评估 401→302 是否应可配置（或按 web/api 形态区分），
    并在迁移文档写明 API 形态服务的适配方式。
  - 结果：未认证请求默认恢复 0.8 的 401（修复 302 跳不存在 /login 的死链），302 跳转
    改为显式配置（8e8ff806）；迁移文档写明两种形态配法。

- [x] #54: **web：会话解码 allowed_classes=false 导致业务身份对象被丢弃（全员被登出）**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：kuiper/web 会话解码用 unserialize(allowed_classes:false)——安全
    加固（防会话 payload 触发任意类 __destruct/__wakeup）。旧格式里直存
    的身份对象会变 __PHP_Incomplete_Class，框架按键丢弃 + warning
    「用户需重新登录」（web/src/session/CacheStoreSession.php:255-312）。
    业务侧后果：**所有已登录用户被判未登录**（common-services 迁移
    admin-center 实测：签发方切 0.9 后老会话全部失效）。
  - 需求：提供受控的会话对象白名单配置（allowed_classes 白名单，仅显式
    列出业务身份类，默认仍为 false 保持加固）；或在迁移文档给出明确路径
    （业务改存数组 + 自定义 SessionStorage 工厂还原对象，admin-center 的
    IdentitySessionStorage 是现成范例）；并把该 warning 升级为可观测信号
    （避免静默全员登出）。
  - 结果：新增会话对象白名单配置（application.web.session.allowed_classes，默认仍 false
    保持加固）；__PHP_Incomplete_Class 丢弃信号升级为 error 级 + 计数可观测
    （8d7ffb23）；迁移文档给出 admin-center IdentitySessionStorage 现成范例。

- [x] #55: **rpc：错误响应的 error.data 编码格式变化与 HTTP 状态码语义**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：0.9 的 TarsHttpJsonRpcCodec::encodeException 产出
    base64(json{class,message,code})，而 0.8 客户端按
    base64(php-serialize) 解码——0.8 客户端解码失败后降级抛
    ServerException(code,message)，**码与消息不变但多一条 unserialize
    warning**，且「按 data 重建异常」的调用方拿不到原异常类型；该方法
    是 private，业务侧无法覆写（强改需把框架逻辑复制进业务仓）。
    另：0.9 错误路径的 HTTP 状态码从 0.8 的 500/400 变为 **200**
    ——0.8 客户端不检查状态码，但 APISIX/监控的 5xx 告警规则会失效。
    （common-services 迁移 pay-gateway 逐字节实测发现，成功路径与
    资金/订单状态用例均逐字节一致，差异仅落在错误路径。）
  - 需求：评估 ① error.data 是否提供 0.8 兼容编码（php-serialize）或
    提供可覆写点/编码策略配置；② 错误路径的 HTTP 状态码语义（保持
    5xx 以适配现有 5xx 告警，还是统一 200 并同步告警规则）；
    补双栈兼容回归测试。
  - 结果：新增 ErrorDataEncoderInterface 策略接口（默认 Json；可选 PhpSerialize 兼容 0.8
    双栈）并将 encodeException 放开为 protected；新增 RPC_SERVER_ERROR_DATA_ENCODING
    （默认 json）与 RPC_SERVER_ERROR_HTTP_STATUS（默认 200，可选 0.8 的 500/400 供 5xx
    告警部署）两个独立开关，默认值与 0.9 现状逐字节一致（2829e512）。

- [x] #56: **web：视图注入只对实现 ViewAwareInterface 的组件生效，缺实现时静默 500**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：kuiper/web 的 WebConfiguration::getDefinitions 只对实现了
    ViewAwareInterface 的组件注入视图（BeanAwareInjection），而框架自带的
    web\controller\AbstractController 仅 implements ControllerInterface——下游
    自定义基类若未 implements ViewAwareInterface，视图**静默不注入**，
    render()/$this->view 在运行时抛错（HTTP 500，common-services 迁移
    weixin-platform 实测：winwin/support 0.9 的 AbstractController 即缺该
    接口，GET /open-platform/auth 由 200 变 500）。
  - 需求：评估 web\controller\AbstractController 是否应默认
    implements ViewAwareInterface（对齐 0.8 行为），或至少在缺视图时给出
    可读错误而非运行期 500；并把「自定义基类需实现 ViewAwareInterface」
    写进 v0.8→v0.9 迁移指南。
  - 结果：AbstractController 默认 implements ViewAwareInterface（对齐 0.8），缺视图给
    可读错误；实现经 LazyView 延迟注入——修复直接注入真实视图导致纯 API 应用启动期
    LoaderError 的回归（d2a1eb2a）。

- [x] #57: **db：update() 的主键卫语句使唯一键更新失效**（2026-12-04 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：0.9 的 AbstractCrudRepository::update() 生成的 SQL 带主键卫语句
    （WHERE pk = 旧值），当业务用**唯一键做业务标识变更**（如把某行的
    unique_key 从 A 改为 B）时，卫语句按旧唯一键定位 → 更新 0 行静默失败
    ——common-services 迁移 spider 实测（0.8 无卫语句可更新）。
  - 需求：update() 支持显式指定定位键（主键/唯一键/复合），卫语句仅按
    主键生成；或提供 updateByUniqueKey()；补唯一键更新回归测试。
  - 结果：新增 updateByNaturalId()——按 #[NaturalId] 定位、跳过主键卫语句、返回受影响
    行数使 0 行更新可观测；update() 默认行为不变（33f5fa6e）。

- [x] #59: **tests：环境差异回归工序（无扩展/无外部服务形态必须绿）**（2026-12-06 Ye Wenbin 登记；2026-12-08，Ye Wenbin 执行）：
  - 现状：kuiper/task 合入 v0.9 后**主 CI 12 个 job 全红**，而本机亲跑
    全量全绿——差异在形态：task 测试引用 Swoole 类无守卫（无 ext-swoole
    的矩阵列加载即炸）、beanstalkd 集成测试在无该 service 时未干净 skip。
    即「本地全量零回归」不等于「CI 能过」（#43-#58 同批登记）。
  - 需求：① 新增涉及扩展/外部服务（swoole、beanstalkd、redis、mysql、
    pgsql 等）的包，必须证明「无扩展/无外部服务形态」与常规形态两种 CI
    都绿：测试用 @requires extension xxx / class_exists 守卫 + 外部服务
    不可达时 markTestSkipped 且不留未初始化的 typed property；
    ② 合并前检查项里固定包含一列「无扩展形态」（CI 矩阵或容器），把
    环境差异从「靠人记得」变成「必跑项」。
  - 结果：test.yml 新增 no-extensions job（PHP 8.2/8.6 两列，无扩展无 service 全量
    phpunit 必绿），并把无服务形态原有 116 个 "Class Redis not found" Error 按
    #[RequiresPhpExtension]/class_exists 守卫修成干净 skip（实测 4630 tests / 0 error /
    544 skip）；docs/CONTRIBUTING.md 加「合并前检查清单」（c192f305）。