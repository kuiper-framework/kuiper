# TODO

<!--
格式约定：
- [ ] #<id>: **主题**（YYYY-MM-DD 姓名登记）：
- [x] #<id>: **主题**（YYYY-MM-DD 姓名登记；YYYY-MM-DD，姓名 执行）：

登记段用「日期 + 空格 + 姓名 + 登记」，执行段用「；日期 + 逗号 + 姓名 + 执行」。
未完成条目按登记日期倒序排列在「未完成」段，已完成条目移到「已完成」段。
-->

## 未完成

- [ ] #15: **CI 增加 composer audit 安全公告扫描**（2026-12-04 Ye Wenbin 登记）：
  - 现状：grep .github/workflows/*.yml 无任何 audit 步骤，依赖漏洞公告完全
    依赖人工（本轮各次 composer update 都是 worker 手跑 audit 才发现的）。
  - 需求：deps-weekly.yml（已在 v0.9 分支，需同步默认分支才能 cron 生效）
    增加 `composer audit` 步骤；主 CI 加观察式 audit（可先不阻断）。
  - 参考：deps-weekly.yml 已含失败自动开/更新 issue 的模式可复用。

- [ ] #16: **开启 GitHub 仓库安全功能（Dependabot / secret scanning / dependency review）**（2026-12-04 Ye Wenbin 登记）：
  - 现状：gh api repos/kuiper-framework/kuiper 实测三项均为 null（未开启）。
  - 需求：开启 vulnerability alerts、secret scanning、dependency review
    （gh api -X PUT repos/kuiper-framework/kuiper/vulnerability-alerts 等，
    需 owner 在 GitHub 设置层面确认授权）。

- [ ] #17: **添加 SECURITY.md 漏洞报告政策**（2026-12-04 Ye Wenbin 登记）：
  - 现状：仓库根无 SECURITY.md，无漏洞报告渠道说明。
  - 需求：补 SECURITY.md（报告渠道、响应流程、支持版本矩阵
    ——与 compatibility.md 的版本支持表保持一致）。

- [ ] #18: **第三方 GitHub Actions 改 SHA pinning**（2026-12-04 Ye Wenbin 登记）：
  - 现状：全部 workflows 用 tag 引用（actions/checkout@v4、setup-node@v4、
    extractions/setup-just@v2、shivammathur/setup-php@v2），action 仓库被攻破时自动中毒。
  - 需求：改 commit SHA pinning + 注释保留版本号；配合 Dependabot（#16 开启后）
    可自动升级 SHA。权衡：维护成本略增。

- [ ] #19: **框架全面安全审计**（2026-12-04 Ye Wenbin 登记）：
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

- [ ] #20: **量化 0.8 线的安全暴露面（0.8 lock 跑 composer audit）**（2026-12-04 Ye Wenbin 登记）：
  - 现状：dev 集群大量服务仍跑 kuiper 0.8.x（audit 报告
    /home/yewenbin/kuiper-dotenv-audit-20261203.md：develop 44 服务全 0.8.x）；
    0.8 依赖的 symfony 6.4 老版本与 0.9.4 收紧的安全下限（6.4.40/6.4.51/7.4.24，
    见 compatibility.md）是否覆盖 0.8 线未量化。
  - 需求：用 0.8 lock（如 winwin-ip 的 lock）跑 composer audit，输出漏洞清单
    与影响评级，为「0.8 服务升级到 0.9.4」的排期提供数据。

- [ ] #21: **治理记录：SPLIT_TOKEN 权限范围**（2026-12-04 Ye Wenbin 登记）：
  - 现状：Split & Release 使用的 org secret SPLIT_TOKEN 对 kuiper-framework
    全部仓库有 contents:write，作用域较宽。
  - 需求：不必改（既有架构），但在 ci/split-repo/README.md 标注 token 权限
    范围与最小化建议（如后续可按仓单独建 token）。

- [ ] #22: **评估分支保护规则**（2026-12-04 Ye Wenbin 登记）：
  - 现状：v0.9 与默认分支无分支保护，tag/release 由维护者直接 push
    （单人维护 + worker 流程下实际风险低）。
  - 需求：评估是否需要保护规则（如禁止 force push、要求 CI 过）；若团队
    扩大再启用，先记录决策即可。

## 已完成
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
