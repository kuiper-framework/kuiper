# cache / logger / serializer 模块审核报告

> 审核基线：kuiper-v9 分支 `v0.9`（commit `9758e2e08f9e27bbfa95594533a33355a8b5a7da`，工作区 clean）
> 审核范围：docs/modules/{cache,logger,serializer}/*.md（15 篇）↔ src/{cache,logger,serializer}/**、tests/{cache,logger,serializer}/**、tests/integration/{cache,logger,serializer}/**
> 审核人：Orca worker（agent claude）　日期：2026-11-29
> **快照说明**：本报告为 2026-11-29 的只读审核快照，正文中的测试数量、文件数、行号引用均为当时的实测值。仓库迁入 monorepo 布局后，代码路径统一为 `<包>/src/…`、`<包>/tests/…`（本文已批量改写）。当前实际全量测试为 2701 tests / 7372 assertions，与正文记录的数字有出入属正常。
> 分支：`audit/cache-logger-serializer`（基于 v0.9），仅新增本报告文件

## 一、结论速览

| 模块 | 文档数 | 代码文件 | 测试文件(直接) | 文档一致性 | 示例正确性 | 测试覆盖 | Clean Code | 设计 | blocker | major | minor | nit |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| cache | 6 | 17 | 15 | 6 处偏差 | 5 处错误 | 4 处缺口 | 4 | 3 | 1 | 8 | 8 | 3 |
| logger | 5 | 5 | 11 | 5 处偏差 | 6 处错误 | 2 处缺口 | 3 | 2 | 2 | 6 | 5 | 2 |
| serializer | 4 | 27 | 12 | 6 处偏差 | 7 处错误 | 3 处缺口 | 4 | 3 | 1 | 7 | 5 | 3 |

静态检查现状（本次实测，均为干净通过）：
- `./vendor/bin/phpstan analyse src/cache src/logger src/serializer` → **[OK] No errors**（level 9）
- `./vendor/bin/php-cs-fixer fix --dry-run --config=.php-cs-fixer.dist.php src/cache src/logger src/serializer` → **Found 0 of 54 files**
- `./vendor/bin/phpunit tests/{cache,logger,serializer} tests/integration/{cache,logger,serializer}` → **480 tests, 1023 assertions, OK**（7 warnings、4 skipped、2 PHPUnit deprecations）

## 二、blocker / major 问题清单（owner 最关注）

### blocker

#### [blocker] 文档所有容器构建示例调用不存在的静态方法 `ContainerBuilder::build(__DIR__)`
- 文档：docs/modules/cache/index.md:79、111；docs/modules/cache/psr-implementation.md:135、170、202、231、460、494；docs/modules/cache/configuration.md:688（logger/serializer 文档无此写法，但 docs/guide/installation.md:120 与 tests/Documentation/DiContainerTest.php:19 的内嵌示例同样受影响）
- 代码：di/src/ContainerBuilder.php:436 `public function build(): ContainerInterface` —— **非静态、零参数**；正确用法是 `new ContainerBuilder($classLoader, $config)` 后 `->build()`（见 tests/integration/di/IndexTest.php:45）
- 证据：实际执行 `php -r 'ContainerBuilder::build(__DIR__);'` → `Error: Non-static method kuiper\di\ContainerBuilder::build() cannot be called statically`
- 影响：缓存文档中 9 处"快速开始"示例照抄第一行即 Fatal Error
- 建议：统一改为 `(new ContainerBuilder($classLoader, $config))->build()` 或提供真正的静态入口

#### [blocker] logger handlers-formatters.md 通篇使用不存在的 `basePath()` 函数
- 文档：docs/modules/logger/handlers-formatters.md:53、63、101、111、138、148、181、446、611、641、659、699、722、749、759（16 处）
- 代码：`grep -rn "function basePath" src/` → **无结果**
- 影响：所有 handler/formatter 配置示例复制到 `src/config.php` 即 `Call to undefined function basePath()`
- 建议：改为 `env('LOGGING_PATH')`、`__DIR__.'/logs'` 或框架实际存在的路径解析方式

#### [blocker] `application.logging.loggers.root.handlers` 配置被静默丢弃，整篇 handlers-formatters.md 的核心用法无效
- 文档：docs/modules/logger/handlers-formatters.md:55-73（以及全文所有 `loggers.root.handlers` 示例）
- 代码：logger/src/LoggerConfiguration.php:95 `$loggers['root'] = $this->createRootLogger(...)` 无条件覆盖用户 root 配置；`createRootLogger()`（同文件 106-142 行）只读取 `console`/`level`/`log_file`/`error_log_file`/`processors`，**从不读取用户的 `handlers` 数组**
- 证据：实测——构造含 1 个 StreamHandler 的 `loggers.root.handlers` 配置，调用 `createRootLogger()` 返回的 handlers 数量为 **0**（用户配置的 1 个被丢弃）
- 影响：文档教给用户的唯一 handler 配置方式对 root logger 完全不生效且无任何报错；只有非 root 日志器（`loggers.database.handlers` 等）才走 `LoggerFactory::createLogger()` 的 handlers 分支（LoggerFactory.php:328-337）
- 建议：`createRootLogger()` 透传用户 `handlers`，或文档明确"root 只支持 console/log_file/error_log_file 三项 + 自定义 handler 需用非 root 日志器"

#### [blocker] serializer valinor.md 的错误处理章节三重失效：MappingError 被包装、`$error->node()` 不存在、`Messages::flattenFromNode()` 不存在
- 文档：docs/modules/serializer/valinor.md:232、344、447、575、690、742（`catch (\CuyZ\Valinor\Mapper\MappingError)` + `$error->node()` + `\CuyZ\Valinor\Mapper\Tree\Message\Messages::flattenFromNode()`）；docs/modules/serializer/configuration.md:428-440 同样
- 代码：serializer/src/adapter/ValinorSerializerAdapter.php:137-143 把 MappingError 捕获后统一 `throw new SerializeException(...)`；vendor/cuyz/valinor/src/Mapper/MappingError.php 只有 `messages()/type()/source()`，**没有 `node()`**；Messages 类（Mapper/Tree/Message/Messages.php）**没有静态方法 `flattenFromNode`**（Valinor 2.3 的 API 是 `$error->messages()` + `foreach`)
- 证据：实测映射失败 → 捕获到的异常是 `kuiper\serializer\exception\SerializeException`，`instanceof MappingError` 为 **否**
- 影响：valinor.md 的核心卖点"详细树形错误报告"通过文档 API 完全无法获得；所有 catch 块是死代码
- 建议：文档改用 `$e = SerializeException; $e->getPrevious() instanceof MappingError` + `$error->messages()` 的写法，或让适配器保留 MappingError 作为异常类型

### major（cache）

#### [major] PSR-6/PSR-16 合规性声明与实现不符
- 文档：docs/modules/cache/psr-implementation.md:5「完全实现了 PSR-6（缓存接口）和 PSR-16（简单缓存接口）标准」
- 代码：cache/src/stash/CacheItem.php:105-107 负 TTL 抛全局 `\InvalidArgumentException`（实测确认，不是 `Psr\Cache\InvalidArgumentException`）；`kuiper\cache\stash\InvalidArgumentException`（cache/src/stash/InvalidArgumentException.php:16，实现了 PSR 接口）定义后**从未被使用**；PSR-6 要求的保留字符键（`{}()/\@:`）校验完全缺失（实测 `'bad{}/\@:key'` 可正常存取）
- 附加：docs/modules/cache/psr-implementation.md:781 的"异常处理"示例捕获 `Psr\SimpleCache\InvalidArgumentException`，而实现抛的是全局 `\InvalidArgumentException`（cache/src/SimpleCache.php:93、98、143；是父类方向相反，PSR 异常捕不住全局异常）→ 该示例的 catch 分支永远不触发
- 建议：负 TTL 改抛 stash\InvalidArgumentException；补 key 校验；文档如实说明合规边界

#### [major] RedisDriver 的 `clear()` 语义：`clear(null)` 不清空、层级级联删除对普通键无效
- 文档：docs/modules/cache/cache-drivers.md:41（`clear(null)` 表示清空所有）、387-391（`$pool->deleteItem('user/profile')` 级联删除所有子键）；docs/modules/cache/index.md:228（支持级联删除）
- 代码：cache/src/stash/driver/RedisDriver.php:92-108 —— `clear(null)` 直接 `return true` 不做任何事；级联失效仅在 `str_starts_with($key, 'group.')` 时触发，且其机制（递增索引）只能让**之后**的写入换键，无法使已存在的子键失效（读路径 makeKeyString 按当前索引拼键取值）；`Composite::clear(null)`（Composite.php:86-89）会把 true 汇总返回，使 `CacheItemPool::clear()` 在含 Redis 驱动时"看起来成功"但 Redis 数据原样保留
- 影响：PSR-6 `clear()` 对 Redis 层静默失效；文档的级联删除承诺无法兑现
- 建议：实现 scan+del 或版本号方案，并在文档说明限制

#### [major] Redis 键命名规则文档（及代码注释）与实际生成的键不符
- 文档：docs/modules/cache/cache-drivers.md:404-407（`simple` → `md5("cache:::simple")`；`path/to/key` → `md5("cache:::path_1:::to_2:::key_3")`）；docs/modules/cache/configuration.md:426-432（`{namespace}:{cache_key_hash}` 带冒号）
- 代码：cache/src/stash/driver/RedisDriver.php:149-151 一级键返回 `prefix.md5($nodeList[0])`，而 `$nodeList[0] = md5('simple')`，实际是 **md5(md5('simple')) = 208d0a7edf964cddd4df8cccac36cc72**，不是 `md5('cache:::simple') = 0e24cbe3bd066dfceebd4bdb237edf60`（实测）；前缀与哈希之间无分隔符，`myapp` + md5 而非 `myapp:xxx`；多级键实际是 `md5('cache:::'.md5('path').'_'.$i.':::'.md5('to').'_'.$j.':::'.md5('key').'_'.$k.':::')`
- 附加：RedisDriver.php:139-143 的方法 docblock 写着与文档相同的错误格式（示例 `makeKeyString('simple') → md5('cache:::simple')`）
- 影响：用户无法按文档预测/排查 Redis 中的键；代码内注释同样误导维护者
- 建议：修正文档表格与代码 docblock，统一「prefix 直接拼接」的事实

#### [major] DriverInterface 文档把命名空间写错
- 文档：docs/modules/cache/cache-drivers.md:16 `namespace kuiper\cache\stash\driver;`
- 代码：cache/src/stash/DriverInterface.php:14 `namespace kuiper\cache\stash;`
- 影响：按文档实现自定义驱动的用户会 `implements` 一个不存在的接口（driver 子命名空间里并没有 DriverInterface）
- 建议：修正命名空间

#### [major] cache/configuration.md 的 Bean 方法名与代码不一致
- 文档：docs/modules/cache/configuration.md:284 `public function kuiperCacheItemPool(...)`
- 代码：cache/src/CacheConfiguration.php:212 `public function cacheItemPool(...)`
- 影响：Bean 名跟随方法名，按文档覆盖/引用该 Bean（如 `#[Inject('kuiperCacheItemPool')]`）会失败
- 建议：改为 `cacheItemPool`

#### [major] 「lifetime 0 表示永久缓存」与实际行为不符，且默认 300 秒 TTL 未记载
- 文档：docs/modules/cache/configuration.md:25-26（`'lifetime' => 3600, // 0 表示永久缓存`）
- 代码：cache/src/CacheConfiguration.php:261-265 —— lifetime 为 0 时**不调用** `setDefaultTtl`，于是 `CacheItemPool` 使用字段默认值 **300 秒**（cache/src/stash/CacheItemPool.php:30、CacheConstants.php:21 `DEFAULT_TTL = 300`）
- 证据：实测 `new CacheItemPool(new Ephemeral())->getDefaultTtl()` = 300
- 影响：按文档理解会得到 5 分钟后静默过期的缓存；文档从未提及 300 秒这一隐性默认
- 建议：文档写明「0 = 使用内置默认 300 秒」，或把 0 语义改为不过期

#### [major] `CACHE_MEMORY_LIFETIME` 在两条路径下语义都不对
- 文档：docs/modules/cache/index.md:240「内存缓存生命周期（秒）默认 1」；docs/modules/cache/multi-level-cache.md:125、427 `new Ephemeral(['maxItems'=>1000, 'lifetime'=>60])` 并注释「L1: 1 分钟」
- 代码：cache/src/CacheConfiguration.php:183-189 —— 配置路径下 `memory.lifetime` 被换算为 `maxLifetime = lifetime * 2`（即 60 变成 120 秒上限），而非 TTL；cache/src/stash/driver/Ephemeral.php:44-84 —— `setOptions` 只认 `maxItems/serialized|serialize/allowed_classes/fillRate/maxLifetime/timeFactory`，**不认 `lifetime`**
- 证据：实测 `new Ephemeral(['maxItems'=>1000, 'lifetime'=>60])` 后 `maxLifetime = 0`（选项被忽略）
- 影响：多级缓存文档"各级设置不同 TTL"的核心示例（L1 短 TTL）实际完全无效
- 建议：Ephemeral 支持 `lifetime` 选项或在文档删除该写法；说明配置路径下的 ×2 行为

#### [major] cache/testing.md 多个示例无法通过
- 文档：docs/modules/cache/testing.md
  - :818-824 `testEmptyKey` 期望 `new ArrayCache()->get('')` 抛 `\InvalidArgumentException`——实测返回 `null`（cache/src/ArrayCache.php:75-86 无任何校验），该测试必然失败
  - :319-334 `testDeleteByPrefix` 期望 `deleteItem('user:profile')` 删除 `user:profile:123`/`user:settings:123`——RedisDriver 只做精确键 del（cache/src/stash/driver/RedisDriver.php:100），两个断言必然失败
  - :786-807 dataProvider 把 `ArrayCache`（PSR-16）和 `Ephemeral`（DriverInterface）作为 `CacheItemPoolInterface $cache` 参数传入 → TypeError
  - :499-565 `InMemoryCachePool` 引用的 `InMemoryCacheItem` 类在文档中不存在；`save()` 里 `$item->get()` 对自定义 item 无值可用
- 建议：与 tests/integration/cache/CacheDriversTest.php 的真实写法对齐

### major（logger）

#### [major] `env('LOGGING_CONSOLE', false)` 直接 TypeError；`.env` 中 `LOGGING_CONSOLE=false` 是语义陷阱
- 文档：docs/modules/logger/configuration.md:64 `'console' => env('LOGGING_CONSOLE', false)`；:33 生产示例 `.env` 写 `LOGGING_CONSOLE=false`
- 代码：helper/src/functions.php:16 `function env(string $name, ?string $default = null): ?string`
- 证据：实测 `kuiper\helper\env('LOGGING_CONSOLE', false)` → `TypeError: ... must be of type ?string, bool given`
- 影响：configuration.md 给出的标准配置模板本身就是 Fatal；若用户改成 `env('LOGGING_CONSOLE')`，`.env` 里的字符串 `"false"` 又是 truthy（LoggerConfiguration.php:117 `!empty(...)`），控制台日志在"关闭"时反而打开
- 建议：文档统一用框架默认写法 `'true' === env('LOGGING_CONSOLE')`（LoggerConfiguration.php:78）

#### [major] `LOGGING_PATH` 的"默认 {项目根目录}/logs"只在经 Runtime 启动时成立
- 文档：docs/modules/logger/configuration.md:19（默认值 `{项目根目录}/logs`）
- 代码：logger/src/LoggerConfiguration.php:75 `'path' => env('LOGGING_PATH')` 无默认 → `createRootLogger()` 的 `isset($config['path'])` 为假 → **不创建任何文件 handler**；默认值只在 runtime/src/Runtime.php:430 提供（`env('LOGGING_PATH', $this->getBasePath().'/logs')`）
- 影响：直接用 `ContainerBuilder`（文档演示的用法）且未设 LOGGING_PATH 时，日志既不落文件也不报错
- 建议：文档表格标注前提，或 LoggerConfiguration 补默认

#### [major] 非法 root 日志级别抛 `UnhandledMatchError`（Error 而非 Exception），文档写的是可捕获的 `InvalidArgumentException`
- 文档：docs/modules/logger/configuration.md:447-448（「`'level' => 'invalid'` 抛出: Invalid log level 'invalid'」）、:474-479（示例用 `catch (\InvalidArgumentException)`）
- 代码：logger/src/LoggerConfiguration.php:282-295 `normalizeLevelName()` 抛 `\UnhandledMatchError`（消息 `Unhandled log level "invalid"`）；`Logger::getLevel()` 校验（LoggerFactory.php:192）只覆盖 `application.logging.level` 命名空间配置，不覆盖 root 的 `loggers.root.level`
- 证据：实测反射调用 `normalizeLevelName('invalid')` → `UnhandledMatchError`
- 影响：`.env` 里 `LOGGING_LEVEL=invaild` 这类拼写错误会让应用以 Fatal Error 启动，且文档给出的 try/catch 捕不住
- 建议：统一走 `Level::tryFromName` + 抛 `InvalidArgumentException`；文档同步更正

#### [major] 非 root 日志器的 `file` 键绕过路径校验，且相对路径落在 CWD
- 文档：docs/modules/logger/configuration.md:169-185、configuration.md「多日志器」示例 `['database' => ['level'=>'debug', 'file'=>'database.log']]`
- 代码：logger/src/LoggerFactory.php:364-381 `createFileHandler()` 直接 `dirname($logFile)` + `@mkdir` + `is_writable`，**不经过** `validateLogPath()`（后者仅用于 root 的 log_file/error_log_file，LoggerConfiguration.php:122-134）；`'database.log'` 的 dirname 是 `.`，日志写到进程工作目录
- 影响：同一模块两种文件路径语义（受校验的相对 logging.path vs 不受校验的 CWD 相对路径），且配置键 `file` 可写 `../../x.log` 无拦截
- 建议：`file` 也走 validateLogPath，或文档明确相对 CWD

#### [major] logger/testing.md 的容器构建示例全部无法运行
- 文档：docs/modules/logger/testing.md:331、403、530 `new ContainerBuilder()`；:332、405、532 `$builder->addConfiguration('kuiper\logger\LoggerConfiguration')`
- 代码：di/src/ContainerBuilder.php:88-92 构造函数必须传 `ClassLoader` + `ConfigInterface`；di/src/ContainerBuilder.php:225 `addConfiguration(object $configuration)` 只收对象
- 证据：实测 `new ContainerBuilder()` → `ArgumentCountError`；`addConfiguration('kuiper\logger\LoggerConfiguration')` → `TypeError: Argument #1 ($configuration) must be of type object, string given`
- 附加：:263-271 `testLogCount` 连续 `assertCount(3, ...)` 紧跟 `assertCount(2, ...)`，同一数据上互相矛盾，该测试必失败
- 建议：照 tests/integration/logger/IndexTest.php 的真实构建方式改写

#### [major] logger/index.md 的配置示例键位错误，且用了不存在的 `LOG_LEVEL`
- 文档：docs/modules/logger/index.md:189-196（`return ['logging' => [...]]`）、:244-263（`return ['loggers' => [...], 'logger' => [...]]`）均缺少 `application` 包裹层；:184 与 :192 使用 `env('LOG_LEVEL', 'info')`
- 代码：配置键必须是 `application.logging.*`（LoggerConfiguration.php:73-87）；环境变量是 `LOGGING_LEVEL`；且 `application.logging.level` 是**命名空间级别 map**（LoggerFactory.php:59-61，`is_array($levels) ? $levels : []`），标量会被静默忽略
- 影响：照抄后整段配置无效且无报错；`LOG_LEVEL` 不存在
- 建议：补 `application` 层级、改 `LOGGING_LEVEL`、把 `level` 示例改为命名空间 map 形式

### major（serializer）

#### [major] 所有「`new Serializer()` + DateTime/Enum/Exception」示例的输出与文档不符（正常行为仅在 DI 装配下出现）
- 文档：docs/modules/serializer/index.md:52-78、110-180、506-540、542-570；docs/modules/serializer/normalizer.md:83-99、144-175、229-242
- 代码：serializer/src/Serializer.php:55-77 —— 构造函数默认**不注册任何 normalizer**；DateTime/Enum/Exception 的特殊处理依赖 `serializer.normalizers` Bean（SerializerConfiguration.php:203-221，仅 DI 路径注入）
- 证据：实测 `new Serializer()`：
  - DateTime → `{"startTime":{"timezone":{...},"offset":0,"timestamp":1710496800}}`（文档：`"2024-03-15T10:00:00+00:00"`）
  - Exception → 普通数组 **含 `file`/`line`**（泄露服务器路径！文档：base64 JSON）；注册 ExceptionNormalizer 后才不泄露
  - 枚举 → `{"status":{"name":"DRAFT","value":"draft"}}`（文档：`"PENDING"`/`"draft"`）
- 影响：文档全部快速上手示例的"预期输出"都拿不到；裸构造还会把 file/line 序列化出去
- 建议：`new Serializer()` 默认装载内置 normalizer（与 DI 行为对齐），或文档改用 DI 获取实例

#### [major] 枚举序列化语义在两种实现之间不一致，切换即破坏 payload
- 文档：docs/modules/serializer/normalizer.md:174（输出 `"status":"PENDING"`）、index.md:539（输出 `"status":"draft"` —— 本身就自相矛盾）；valinor.md:791「在两种序列化器之间灵活选择，无需修改业务代码」
- 代码：serializer/src/normalizer/PhpEnumNormalizer.php:27-29 序列化为 **name**；Valinor 适配器走 Valinor 原生行为序列化为 **value**
- 证据：实测同一 `Task` 对象——kuiper(normalizer 注册后) `toJson` → `"status":"DRAFT"`；Valinor 适配器 → `"status":"draft"`；且 Valinor 适配器对 kuiper 生成的 `"status":"DRAFT"` 反序列化**直接报错**（`Value 'DRAFT' does not match string value 'draft'`）
- 影响：SERIALIZER_TYPE 切换是文档主推的"零改动切换"，但枚举/DateTime 的线上 payload 并不兼容
- 建议：文档明确两种实现的序列化差异，或统一枚举语义（建议都序列化为 value）

#### [major] `new Serializer(strictMode: true, allowedClasses: [...])` 不存在
- 文档：docs/modules/serializer/index.md:726-729
- 代码：serializer/src/Serializer.php:55-60 构造参数为 `(?ClassMetadataFactory, array $normalizers, ?CompiledTypeValidator, array $allowedClasses)`
- 证据：实测 → `Error: Unknown named parameter $strictMode`
- 建议：改为经配置启用严格模式（文档 configuration.md 的做法），或补构造参数

#### [major] 「多级元数据缓存（L1 ArrayCache/L2 文件/L3 Redis + HMAC-SHA256 签名）」与实现不符；HMAC 签名实际未实现
- 文档：docs/modules/serializer/index.md:8、355-378（三级缓存架构图 + 「带有 HMAC-SHA256 签名验证」）；docs/modules/serializer/configuration.md:88（`SERIALIZER_SECRET_KEY`「元数据签名密钥，用于验证缓存数据完整性」）
- 代码：serializer/src/ClassMetadataFactory.php:34（内存缓存是无界 `private array $memoryCache`，无 TTL）、:56-89（持久缓存只有一个 PSR-6 `metadataCache` 池，文件驱动，`:106 expiresAfter(3600)`）；serializer/src/compiler/CompiledTypeValidator.php:38-39 `$secretKey` **从未被读取**（`@phpstan-ignore property.onlyWritten`），文件名只是 `sha256($code)`（:74），读取时（:77、:89）**无任何签名校验**
- 影响：文档宣传的 Redis L3/60s/256 项/HMAC 均不存在；`SERIALIZER_SECRET_KEY` 是"生产强制要求设置、设置了也没用"的假开关（getSecretKey() 在 prod 缺失时抛异常，SerializerConfiguration.php:106-112）
- 建议：要么补齐 HMAC 校验（用上 secretKey），要么文档删除相关声明

#### [major] serializer/configuration.md 大量幻影配置键与不符的清单
- 文档：docs/modules/serializer/configuration.md
  - :21 `SERIALIZER_METADATA_CACHE_ENABLED`、:39-41 `application.serializer.metadata_cache.enabled`、index.md:672-684 `metadata_cache/file_enabled/dir` —— 代码只读 `application.cache.metadata.*`（SerializerConfiguration.php:77-78 引用 `metadataCache` Bean；CacheConfiguration.php:65-69），这些键全部无效
  - :89、:150-152 `SERIALIZER_COMPILATION_ENABLED` / `application.serializer.compilation.enabled` —— `grep` 全 src/ 无任何引用（CompiledTypeValidator 无条件构造，SerializerConfiguration.php:176），幻影配置
  - :259-263 `allowed_classes` 数组写法 —— 代码只接受逗号分隔字符串（:182-185 `is_string($allowedClassesStr)`），数组会被忽略 → `strict_mode + 空白名单` 直接抛异常（:187-189）
  - :296-300 危险类黑名单清单与实际不符：实际是 `Reflection*4 + SoapClient + SimpleXMLElement + DOMDocument + SplObjectStorage + GuzzleHttp\Cookie\FileCookieJar + Monolog\Handler\RotatingFileHandler + Swift_KeyCache_DiskKeyCache`（Serializer.php:343-366），文档列的 `SplFileObject/SplFileInfo/ProcOpen/Popen` 均不在黑名单
  - :324-339 异常示例 `$e->getClassName()` —— 异常类（serializer/src/exception/*.php）**均无此方法**，调用即 Fatal；且 `fromJson` 对不存在类抛的是 `SerializeException`（Serializer.php:194），白名单拒绝抛的也是 `SerializeException`（:310），catch `ClassNotFoundException/NotSerializableException` 基本不会命中
  - :75-79 「环境变量优先级最高」—— 实际机制相反：配置文件先加载，`mergeWhenAbsent`（CacheConfiguration.php:48、SerializerConfiguration.php:54）只在缺省时填 env 默认值
- 建议：逐一与 `SerializerConfiguration` 实际读取的键对齐

#### [major] normalizer.md 的「继承关系处理」示例与实现相反且实例化 abstract 类会 Fatal
- 文档：docs/modules/serializer/normalizer.md:506-515（「Dog 对象会优先使用 DogNormalizer（先注册）」——示例注册顺序是 Animal 在前）、:506 `abstract class AnimalNormalizer` 随后在 :511 被 `new AnimalNormalizer()`
- 代码：serializer/src/Serializer.php:271-275 按注册顺序 `instanceof` 短路——先注册 `Animal::class` 则 Dog 对象命中 AnimalNormalizer；文档自己的「最佳实践 1：具体类型优先」（:519-532）才是正确规则，两段互相矛盾
- 证据：`new AnimalNormalizer()` 对 abstract 类实例化 → Fatal Error
- 建议：示例改为「先注册 Dog，再注册 Animal」，删掉 abstract 声明

#### [major] valinor.md 的适配器自定义示例签名错误
- 文档：docs/modules/serializer/valinor.md:99-113 `new ValinorSerializerAdapter($builder)`（缺第二参数）；:623-637 `parent::__construct($builder, $normalizers)` 第二参传 Kuiper Normalizer 数组
- 代码：serializer/src/adapter/ValinorSerializerAdapter.php:54-57 `__construct(MapperBuilder, NormalizerBuilder)` —— 两参必填且类型固定
- 附加：:608-637 章节标题「组合使用 Kuiper Normalizer」不成立——适配器完全不使用 Kuiper 的 Normalizer（用 Valinor 自带的 Transformer，见 SerializerConfiguration.php:150-160）
- 影响：两个示例均 TypeError；"组合 Normalizer"承诺无法兑现
- 建议：示例补 `new NormalizerBuilder()`；删除或改写 Kuiper Normalizer 集成章节

## 三、按维度的问题清单（完整版）

### 3.1 文档 ↔ 代码一致性

除上述 major 外：

#### [minor] cache/index.md 环境变量表缺 `CACHE_METADATA_ENABLED/FILE_DIR/FILE_TTL`
- 文档：docs/modules/cache/index.md:234-250；代码：cache/src/CacheConfiguration.php:65-69 支持这三个变量，且 configuration.md:96-99 已记载 —— 两篇文档不一致

#### [minor] `SwooleTableCache`、`RedisFactory`、`CacheItemPool::setItemClass/getItemClass`、`CacheConstants::DEFAULT_TTL` 未在任何模块文档出现
- 代码：cache/src/SwooleTableCache.php、cache/src/RedisFactory.php（公开静态 createConnection/buildDsn）、cache/src/stash/CacheItemPool.php:270-289 —— 公开 API 无文档

#### [minor] cache/index.md「Swoole 集成：协程安全的文件操作」与 FileDriver 实现不符
- 文档：docs/modules/cache/index.md:28-32、cache-drivers.md:227、300
- 代码：cache/src/stash/driver/FileDriver.php:234-250 是普通 `file_get_contents/file_put_contents(LOCK_EX)`，无任何 Swoole 协程 hook 相关代码

#### [minor] cache-drivers.md 临时文件名示例缺少随机后缀
- 文档：docs/modules/cache/cache-drivers.md:306 `$tempPath = $filePath . '.tmp.' . getmypid();`
- 代码：cache/src/stash/driver/FileDriver.php:115 还追加 `'-'.bin2hex(random_bytes(8))`（注释明确说 FrankenPHP 多线程下 getmypid 相同）——文档恰好保留了代码已修复的旧写法

#### [minor] logger/index.md「早期级别过滤避免字符串构造开销」不成立
- 文档：docs/modules/logger/index.md:11、300-305
- 事实：`$logger->debug('...'.json_encode($largeData))` 的参数在调用点已求值；`kuiper\logger\Logger` 的级别过滤（Logger.php:55-62）只在配置了命名空间级别时才生效（LoggerFactory.php:79-82），Monolog 自身过滤也不阻止调用点求值

#### [minor] serializer/index.md「循环引用检测」实为深度上限
- 文档：docs/modules/serializer/index.md:414
- 代码：serializer/src/Serializer.php:31、119-121 只有 256 层递归深度限制，无对象身份跟踪（同一对象重复出现会重复序列化）

#### [minor] serializer 文档只列 3 个内置 normalizer，实际有 4 个
- 文档：docs/modules/serializer/normalizer.md:73（DateTime/PhpEnum/Exception 三个）
- 代码：serializer/src/normalizer/BinaryStringNormalizer.php + serializer/src/BinaryString.php 由 DI 注册（SerializerConfiguration.php:217），文档完全未提

#### [minor] `@Configuration` 注解写法过时
- 文档：docs/modules/logger/index.md:167、configuration.md:11；docs/modules/serializer/normalizer.md 示例内 `#[Configuration]` 混用
- 仓库约定：PHP 8 Attribute（`kuiper\di\attribute\Configuration`）

### 3.2 文档代码示例正确性

抽样静态校验了 15 篇文档全部 239 个 ```php 代码块（php -l），并按上文引用实际执行了关键示例。汇总状态：

| 文档 | 代码块数 | 已执行验证 | 静态检查通过 | 发现问题 |
|---|---|---|---|---|
| cache/index | 4 | 2 | 4 | 2（ContainerBuilder::build 静态调用） |
| cache/configuration | 24 | 1 | 23 | 3（Bean 名、lifetime 0、basePath 无） |
| cache/psr-implementation | 22 | 6 | 22 | 3（ContainerBuilder::build ×6 处、异常 catch 失效、CacheMiddleware 双重序列化） |
| cache/cache-drivers | 19 | 2 | 19 | 3（DriverInterface 命名空间、级联删除、键格式） |
| cache/multi-level-cache | 13 | 1 | 13 | 3（Ephemeral lifetime、void Bean cacheWarmer、布隆过滤器示例引用不存在的 `Bloom\BloomFilter`） |
| cache/testing | 13 | 3 | 12 | 4（testEmptyKey、testDeleteByPrefix、dataProvider 类型、InMemoryCacheItem 缺失） |
| logger/index | 8 | 1 | 8 | 2（配置层级、LOG_LEVEL） |
| logger/configuration | 14 | 4 | 11 | 2（env(...,false) TypeError、异常类型） |
| logger/handlers-formatters | 22 | 2 | 21 | 2（basePath、root.handlers 无效） |
| logger/processors | 17 | 2 | 16 | 1（源码摘录与实际不一致） |
| logger/testing | 15 | 3 | 14 | 3（ContainerBuilder、addConfiguration、testLogCount） |
| serializer/index | 24 | 4 | 24 | 4（裸 Serializer 输出、枚举值、strictMode、缓存架构图） |
| serializer/configuration | 8 | 2 | 7 | 3（phantom 键、数组白名单、异常示例） |
| serializer/normalizer | 23 | 2 | 23 | 2（继承示例、内置数量） |
| serializer/valinor | 13 | 3 | 12 | 4（catch MappingError、node()、适配器构造、651 行缺分号） |

状态为「静态检查通过（未执行，原因：示例为配置片段/依赖外部服务）」的块：Redis 连接类示例、`phpunit.xml` 片段（cache/testing.md:749-754 非 PHP）、Mermaid/JSON 输出示例等。

补充执行记录：
- `Composite::actOnAll('storeData')` 反序写入（L3→L2→L1）与文档一致 ✓
- `Composite::getData` 未命中驱动回填同步与文档一致 ✓
- `LoggerFactory` pushProcessor（array_unshift）→「后添加的先执行」（processors.md:15）与实现一致 ✓
- Monolog 3 `LogRecord` 实现 ArrayAccess，logger/testing.md 的 `$records[0]['level_name']` 写法可用 ✓（最初怀疑不成立，已实测排除）

### 3.3 测试覆盖

实测：`./vendor/bin/phpunit tests/cache tests/logger tests/serializer tests/integration/cache tests/integration/logger tests/integration/serializer`
→ **OK, 480 tests / 1023 assertions**（7 warnings、4 skipped、2 deprecations）。4 个 skip 均为需要 Swoole 协程的分支（LoggerConfigurationTest 3 个 + LoggerIntegrationTest 1 个）。

#### [major] RedisDriver 完全没有测试
- 代码：cache/src/stash/driver/RedisDriver.php（205 行，含 makeKeyString 层级键、clear/级联、序列化白名单）
- 现有测试：`grep -rn RedisDriver tests/` 仅命中 cache/tests/CacheConfigurationTest.php:42、51（只断言 Bean 定义存在与否，不测驱动行为）
- 建议：用 `Redis` mock 或真实 redis-server 补 getData/storeData/makeKeyString/clear(null)/group 失效用例——本次发现的多处 Redis 行为问题正是无测试的直接后果

#### [minor] RedisFactory（356 行）无测试
- DSN 解析、unix socket、RedisArray/RedisCluster/Sentinel/Predis 分支、认证失败路径均未覆盖（tests/ 下无任何引用）

#### [minor] Composite 驱动故障回填路径无测试
- cache/src/stash/driver/Composite.php:56-79 的 `getData` 回填逻辑（含吞异常分支）无直接用例；integration 测试只覆盖正常命中

#### [minor] ChainedCache 只有间接覆盖
- tests/integration/cache/MultiLevelCacheTest.php::testChainedCacheBasicUsage 一条；`get` 不回填、`setMultiple` 跳过非字符串键等分支无用例

#### [minor] serializer 的白名单/严格模式缺少直接异常路径测试
- 文档承诺：docs/modules/serializer/configuration.md:250-268（严格模式 + 黑名单）
- 现有测试：serializer/tests/SerializerComprehensiveTest.php 覆盖 happy path 与类型收敛为主；`grep -n allowedClasses serializer/tests/*.php` 无直接用例（`checkClassAllowed`、`matchWildcard`、`isDangerousClass` 三个分支均未测）

#### [minor] 现有测试质量总体评价
- 好的一面：integration 测试大量复刻文档示例（CacheDriversTest/PsrImplementationTest/MultiLevelCacheTest/HandlersFormattersTest/ProcessorsTest/DocumentationExampleTest），断言真实行为而非 mock 自证
- 不足：cache/tests/SwooleTableCacheTest.php:186 的容量测试触发 7 条 `Swoole\Table::set(): unable to allocate memory` PHP warning 仍算通过（Table 容量超限时 set 静默失败，`set()` 返回值未检查，cache/src/SwooleTableCache.php:105）；2 处 PHPUnit doc-comment 元数据弃用（CacheDriversTest、PsrImplementationTest，PHPUnit 12 将不支持）

### 3.4 Clean Code

#### [minor] 静默吞异常 + TODO
- cache/src/stash/driver/Composite.php:63-71 回填失败 `catch (\Exception)` 空处理，`// TODO: 添加日志记录`
- cache/src/stash/driver/Ephemeral.php:98-101、RedisDriver.php:67-70 反序列化失败返回 `[]`，无日志
- cache/src/stash/driver/RedisDriver.php:86-89 storeData 捕获所有异常返回 false
- 建议：接入 LoggerAwareTrait 至少记 warning

#### [minor] `Ephemeral::purge()`/`ArrayCache::purge()` 在 fillRate=0 时不裁剪
- cache/src/stash/driver/Ephemeral.php:159-161、cache/src/ArrayCache.php:67-69：`array_slice($store, -1 * (int)($maxItems * $fillRate))` 在乘积为 0 时变成 `-0` → `array_slice(x, 0)` 保留全部。另注：容量仅在过期清理后才可能触发裁剪，`storeData` 时 `count >= maxItems` 调 `purge()` 后仍可继续超限

#### [minor] `FileDriver::$defaultTtl` 写入后从未读取（死代码）
- cache/src/stash/driver/FileDriver.php:29-40（`@phpstan-ignore property.onlyWritten` 自证）；`ttl` 配置实际无效，文档却宣称「file.ttl 默认 TTL」（cache-drivers.md:239、configuration.md:40）

#### [minor] `SwooleTableCache::clear()` 重建 Table、容量超限静默失败
- cache/src/SwooleTableCache.php:144-151 重建对象在多 worker 环境下其他 worker 仍持旧表；:105 `set()` 失败（warning）未检查返回值；容量测试已现 warning

#### [minor] `CompiledTypeValidator` 的 secretKey 从未使用 + 生成的验证器文件无完整性校验、永不清理
- serializer/src/compiler/CompiledTypeValidator.php:38-39（`property.onlyWritten`）、:74-89（`require` 时若文件已存在则信任之，无 HMAC 验证）；临时目录 `/tmp/kuiper_validator_cache` 无过期清理
- 与文档「HMAC-SHA256 签名验证」宣传直接冲突（见 major）

#### [minor] `CacheConfiguration::applyImplementation` 静默忽略未知驱动名
- cache/src/CacheConfiguration.php:98-105：`implementation` 拼写错误（如 `mem`）不报错、不生效

#### [nit] FileDriver.php:9 license 头损坏（`* 9. * file that was distributed...`）
#### [nit] CacheItemPool::clear() 用 warning 级别记录正常操作（cache/src/stash/CacheItemPool.php:115、123）
#### [nit] CacheItemPool 在 getItem/hasItem/deleteItem/save/commit 上无条件计算 `microtime(true)` 即使未设置 logger（cache/src/stash/CacheItemPool.php:92、100 等）
#### [nit] LoggerConfiguration.php:274-281、LoggerFactory.php:252-263、ClassMetadata.php:95-100、DriverInterface.php:25-26 存在重复/悬空 docblock
#### [nit] MultiLevelCacheMonitor 示例 `explode(':', $key)[0] ?? 'unknown'`（docs/modules/cache/multi-level-cache.md:697）explode 不会返回 null，`??` 为死代码（文档问题，非 src）

### 3.5 设计审核

#### [minor] 多级缓存存在两套语义不同的实现（Composite vs ChainedCache）
- Composite：读路径回填失效层、写路径反序写全部层、支持级联失效；ChainedCache：`get` 逐层 `has()+get()`（双查询）且**不回填**（实测确认）、`setMultiple` 静默跳过非字符串键
- 文档把两者并列在 multi-level-cache.md 里但未说明差异，示例还把 ArrayCache 对标注成「L2: 文件缓存」
- 建议：文档明确选型指引（池化场景用 Composite，PSR-16 简单链用 ChainedCache），或让 ChainedCache 复用 Composite 的回填策略

#### [minor] root logger 配置的「读取-覆盖」结构易碎
- LoggerConfiguration.php:95 无条件覆盖 `$loggers['root']`，导致 root 无法扩展 handler（见 blocker）；建议 `mergeWhenAbsent` 语义同样作用于 loggers.root.handlers

#### [minor] cache 模块对 otel/swoole 的硬依赖方向
- cache/src/CacheConfiguration.php:32-34 引入 `kuiper\otel\redis\*` 与 `kuiper\swoole\pool\*`；otel 通过 `$container->has()` 做了优雅降级（:119）✓，但 swoole 连接池是编译期 import，单测环境需加载 swoole 扩展才能覆盖该分支（现有 4 个 skip 即此原因）

#### [minor] `Serializer` 的黑白名单与类型校验耦合在同一类
- serializer/src/Serializer.php:280-366：白名单/通配符/黑名单全部内联在 Serializer；`matchWildcard` 对任意以 `*` 结尾的字符串按「去掉末尾 2 字符」处理（`App\Entity*` 与 `Foo*` 语义一样），建议抽成 `ClassAuthorizer` 并在文档写清通配符规则

#### [minor] `ValinorSerializerAdapter::normalize` 对 Exception 走手写 base64、其余走 Valinor
- serializer/src/adapter/ValinorSerializerAdapter.php:107-127：注释自述「Valinor Transformer 无法覆盖内置处理」；这条特判与 kuiper ExceptionNormalizer 保持了一致 ✓，但枚举差异（name vs value）没有对齐（见 major）

#### [minor] 未接线的 Valinor Converter/Transformer 死代码 + 空文件
- serializer/src/adapter/valinor/ 下 `DateTimeConverter/EnumConverter/ExceptionConverter/EnumTransformer/ExceptionTransformer` 在全 src/ 无引用（仅 SerializerConfiguration 注册了 `DateTimeTransformer`）；**`ObjectTransformer.php` 是 0 字节空文件**（已确认 `wc -c` = 0）
- 建议：接入或删除；空文件必删

#### [nit] `LoggerFactory::normalizeLogLevel`（LoggerFactory.php:288-301）用 8 分支 match 罗列合法值，可用 `Level::tryFrom($level)` 替代
#### [nit] `Logger` 的 `$LEVELS`（Logger.php:26-35）用「数字越大越不重要」的反直觉映射，且未知级别按 0（最高优先级）全记录（:58）——注释已说明，但语义上"未知级别全记录"值得商榷

## 四、值得肯定的做法

1. **FileDriver 的原子写与并发注释**：临时文件名含 `getmypid()+random_bytes`、POSIX rename 原子覆盖、写失败清理临时文件（cache/src/stash/driver/FileDriver.php:111-147），注释清楚说明了 FrankenPHP 多线程动机。
2. **phpstan level 9 + cs-fixer 全绿**：三个模块零告警（实测），包括用 `@phpstan-ignore property.onlyWritten` 明确标注已知死属性而不是掩盖。
3. **integration 测试直接复刻文档示例**：tests/integration/{cache,logger,serializer} 与文档一一对应（CacheDriversTest/PsrImplementationTest/HandlersFormattersTest/ProcessorsTest/DocumentationExampleTest），一旦文档与代码同步，这类测试能守住一致性——本报告发现的问题多数正是这些测试没断言到的语义分支。
4. **logger 路径遍历防护**：`validateLogPath` 拒绝绝对路径/`..`/空字节并自动建目录（LoggerConfiguration.php:182-226），有对应单测。
5. **Ephemeral/RedisDriver 的 `allowed_classes` 反序列化白名单**：默认 true 与 symfony/cache 策略一致，并兼容 `['Foo'=>true]` 映射写法（Ephemeral.php:56-65）。
6. **SimpleCache::setMultiple 用 saveDeferred+commit**（SimpleCache.php:96-108），批量写路径正确复用 PSR-6 语义。
7. **`CacheItem::expiresAfter` 对负 TTL 快速失败**（方向正确，只是异常类型不合 PSR）。

## 五、待确认

1. **本报告的结论一律以当前代码实测为准**：旧基线的审查材料（2025-01 / 2026-01 时期的 per-module 报告）已随本次清理从 `docs/reviews/` 移除，不再作为交叉印证来源。
2. **Redis 相关结论未在真实 redis-server 上运行**：RedisDriver 层级键/级联失效的结论基于代码走读 + 反射调用 `makeKeyString`（不连接 Redis），`clear(null)` 行为是直接源码事实；若需端到端确认，需要本地 redis 实例。
3. **Swoole 协程路径**：4 个相关测试因本机未装 Swoole 扩展而 skip，协程下的连接池代理（CacheConfiguration::redis）行为未验证。
4. **`application.cache.namespace` 仅作用于 Redis 驱动前缀**：从 cacheItemPool（CacheConfiguration.php:240-247）读代码确认，但「namespace 对 File/Ephemeral 驱动无效」这一点未跑集成用例验证。
5. 文档中 `docs/modules/cache/psr-implementation.md:764` 的 `Psr\SimpleCache\CacheException` 等接口在 vendor 未安装前无法逐一打开（vendor 为指向主 checkout 的符号链接，psr/simple-cache v3 应包含该接口），该示例的问题点已在 catch 类型不匹配处另行记载。

## 六、实际执行过的验证命令与结果

| 命令 | 结果 |
|---|---|
| `./vendor/bin/phpunit tests/{cache,logger,serializer} tests/integration/{cache,logger,serializer}` | OK — 480 tests, 1023 assertions, 7 warnings, 4 skipped, 2 deprecations |
| `./vendor/bin/phpstan analyse --memory-limit=1G src/cache src/logger src/serializer` | [OK] No errors（level 9） |
| `./vendor/bin/php-cs-fixer fix --dry-run --config=.php-cs-fixer.dist.php --path-mode=intersection src/cache src/logger src/serializer` | Found 0 of 54 files |
| 对 15 篇文档 239 个 ```php 块执行 `php -l` | 片段类失败 32 个（预期），完整示例无语法错误（valinor.md:651 缺分号属语义级） |
| 运行时验证脚本（/tmp，用后即删） | ContainerBuilder::build 静态调用 → Error；env(...,false) → TypeError；root.handlers 丢弃（1→0）；normalizeLevelName('invalid') → UnhandledMatchError；TestHandler 记录可数组访问（排除一个疑点）；RedisDriver 键 = md5(md5('simple'))；ArrayCache::get('') → null；CacheItemPool 默认 TTL 300；负 TTL 异常类型为全局 \InvalidArgumentException；`new Serializer()` 三类输出偏差；Valinor 适配器把 MappingError 包装为 SerializeException、枚举 value 语义、round-trip 失败；new ContainerBuilder()/addConfiguration(string) 两处 TypeError |

临时脚本均已删除，工作区仅新增本报告文件。
