# web / otel 模块审核报告

> 审核基线：kuiper-v9 分支 `v0.9`（commit `9758e2e`，2026-11-29）
> 审核范围：`docs/modules/web/*.md`（8 篇）↔ `web/src/**`（93 文件）、`web/tests/**` + `tests/integration/web/**`（22 个测试类）；
> `docs/modules/otel/*.md`（3 篇）↔ `otel/src/**`（17 文件）、`otel/tests/**`（9 个测试类）
> 审核人：Orca worker（agent claude）  日期：2026-11-29
> **快照说明**：本报告为 2026-11-29 的只读审核快照，正文中的测试数量、文件数、行号引用均为当时的实测值。仓库迁入 monorepo 布局后，代码路径统一为 `<包>/src/…`、`<包>/tests/…`（本文已批量改写）。当前实际全量测试为 2701 tests / 7372 assertions，与正文记录的数字有出入属正常。

## 一、结论速览

| 模块 | 文档数 | 代码文件 | 测试文件 | 文档一致性 | 示例正确性 | 测试覆盖 | Clean Code | 设计 | blocker | major | minor | nit |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| web | 8 | 93 | 22 | 7 条（5 major + 2 minor） | 16 条（12 blocker + 4 major） | 3 条（2 major + 1 minor） | 2 条（1 major + 1 minor） | 3 条（1 major + 2 minor） | 12 | 13 | 6 | 0 |
| otel | 3 | 17 | 9 | 7 条（1 blocker + 4 major + 1 minor + 1 nit） | 0 条缺陷（全部静态检查通过；外部项目示例无法执行） | 2 条（1 major + 1 minor） | 4 条（3 minor + 1 nit） | 3 条（2 major + 1 minor） | 1 | 7 | 6 | 2 |
| 合计 | 11 | 110 | 31 | — | — | — | — | — | **13** | **20** | **12** | **2** |

> 计数口径：一条结论只计一次（2.2 的 W1–W16 逐条计入对应模块的 blocker/major 列；W 表同时是"示例状态"明细）。
> 合计 47 条结论（其中 13 blocker 里 12 条来自 web 文档示例"照抄即跑不通"，1 条是 otel 的运行时缺陷）。

总体判断：

- **otel 模块代码质量高**（不可变 Options、门面短路、InMemoryExporter 测试、phpstan/cs-fixer 全绿），
  文档与代码的配置项核对基本一致，基础设施描述（deploy/otel、端点路径补全）完全准确。
  但存在 **1 个 blocker 级运行时缺陷**（OTel 关闭时 `\Redis` Bean 无法解析），
  以及"SDK 由框架自带"这一不成立的依赖声明。
- **web 模块文档严重失真**：8 篇文档中的控制器/路由示例几乎全部按"返回数组自动转 JSON +
  路径参数类型转换 + 方法级 `#[ErrorHandler]` + `#[RateLimit(limit:, window:)]`"这套**并不存在的 API**
  编写，照抄会在启动期或首个请求期抛 Error。现有 `tests/Documentation/WebRoutingTest.php`
  只做 `php -l` 语法检查，对这些问题全部绿灯，属于"假保障"。
- web 模块**代码本身**（phpstan 0 错误、cs-fixer 0 待修复）质量尚可，问题集中在
  调用约定晦涩（ControllerInvocationStrategy 的两种调用路径）与文档脱节。

---

## 二、按维度的问题清单

### 2.1 文档 ↔ 代码一致性

#### otel

##### [blocker] OTel 未启用（默认）时，配置了 Redis 的应用解析 `\Redis` Bean 直接抛异常
- 文档：docs/modules/otel/configuration.md:49（"`OTEL_ENABLED` | 默认 `false` | 关闭时所有 OTel Bean 不注册、零开销"）；index.md:11-12 同
- 代码：cache/src/CacheConfiguration.php:117-125（`if ($container->has(RedisTracer::class)) { $tracer = $container->get(RedisTracer::class); ... }`）；otel/src/OtelConfiguration.php:182-197（`redisTracer` Bean 带 `#[ConditionalOnProperty('application.otel.enabled', hasValue: true)]`）
- 事实：PHP-DI 的 `has()` 对"可被 autowiring 解析的类"也返回 true（vendor/php-di/php-di/src/Container.php:193-205）。
  `RedisTracer` 构造器含两个无默认值的标量参数（`$serverAddress`、`$serverPort`，RedisTracer.php:36-42），
  于是 `has()` 为 true 而 `get()` 抛 `DI\Definition\Exception\InvalidDefinition`。
  实测（`application.redis` + `CacheConfiguration` + `OtelConfiguration`，与 index.md:71-89 快速开始完全一致）：

  - `OTEL_ENABLED=false`（默认）→ `Redis bean FAILED: InvalidDefinition: Entry "kuiper\otel\redis\RedisTracer" cannot be resolved: Parameter $serverAddress of __construct() has no value defined or guessable`
  - `OTEL_ENABLED=true` + `OTEL_INSTRUMENTATION_REDIS_ENABLED=false` → 同样 FAILED
  - `OTEL_ENABLED=true` + redis 埋点开启 → OK（返回 `kuiper\otel\redis\TracingRedis`）

- 影响：任何使用 redis 缓存驱动、且未开 OTel（即默认状态）的应用，首次取 `\Redis` Bean 即崩。
  直接违反文档"关闭时零开销 / Bean 不注册"的承诺。
- 建议：CacheConfiguration 里不要用 `has()` 探测条件 Bean；改为 OtelConfiguration 在启用 redis 埋点时
  显式向 `application.redis` 配置节写入 `class => TracingRedis::class`（配置驱动，与 middleware 挂载同机制），
  或者给 `RedisTracer` 的标量参数提供可 autowire 的注入方式。

##### [major] 文档声称 OTel SDK 依赖"由 kuiper 自带"，实际只是 suggest
- 文档：docs/modules/otel/ip-server-example.md:42-43（"OTel PHP SDK 依赖（`open-telemetry/sdk`、`open-telemetry/exporter-otlp`）由 kuiper 自带，应用无需显式声明"）
- 代码：composer.json `require` 段没有 open-telemetry/*；三个包只在 `require-dev`（composer.json:93-95）与 `suggest`（composer.json:130-132）
- 事实：应用以普通 composer 依赖安装 kuiper 时不会得到 OTel SDK；此时
  `#[ConditionalOnClass(TraceContextPropagator::class)]`（OtelConfiguration.php:44）触发
  `ConfigurationDefinitionLoader::isConfigurationEnabled()`（di/src/ConfigurationDefinitionLoader.php:98-105），
  **整个 OtelConfiguration 被跳过**：设了 `OTEL_ENABLED=true` 也不报错、不打日志、静默无效。
- 影响：按文档操作的用户会得到"一切配置了但没有任何 trace"的静默失败。
- 建议：三选一并写入文档：a) 把 open-telemetry/* 移入 `require`（简单但加重默认依赖）；
  b) 新增 `kuiper\otel\OtelMissingException`/日志告警：`OTEL_ENABLED=true` 而类不存在时显式报错；c) 至少在 configuration.md「启用方式」首条写明必须 `composer require open-telemetry/sdk open-telemetry/exporter-otlp`。

##### [major] "ResilienceConfiguration 已随模块删除"与事实不符
- 文档：docs/modules/otel/ip-server-example.md:206（"`kuiper\resilience\ResilienceConfiguration` 已随模块删除"）
- 代码：resilience/src/ResilienceConfiguration.php 存在，且仍登记在 composer.json `extra.kuiper.configuration` 自动装配清单中
- 影响：按迁移说明删除该配置类的用户会失去 resilience 自动装配。
- 建议：删除该句或改为"已并入 `kuiper\rpc\RpcClientConfiguration`/由 `#[ConditionalOnClass]` 控制"（以实际机制为准）。

##### [major] "`\Redis` Bean 自动替换为 TracingRedis"的归属写错，且掩盖了 blocker
- 文档：docs/modules/otel/configuration.md:83-89（把"`\Redis` Bean 的连接替换为 `TracingRedis`"列为 `OtelConfiguration` 自动完成的第 4 条）
- 代码：替换逻辑在 cache/src/CacheConfiguration.php:117-136，`OtelConfiguration` 里没有任何相关代码
- 影响：读者无法从 OtelConfiguration 源码里找到这条行为，排查时（如上面的 blocker）会走错方向；
  cache 模块反向依赖 otel 模块这一耦合点也没有在文档中出现。
- 建议：在配置指南中写明该行为由 `CacheConfiguration::redis()` 实现，并说明 cache→otel 的依赖方向。

##### [major] 埋点挂载依赖 `getDefinitions()` 的执行顺序，机制上没有保证
- 文档：docs/modules/otel/ip-server-example.md:47-61（要求 `OtelConfiguration` 排在消费方配置类之前）
- 代码：otel/src/OtelConfiguration.php:250-326（`prependWebMiddleware`/`pushHttpClientMiddleware`/`pushRpcMiddleware`/`pushRpcServerMiddleware` 在 `getDefinitions()` 里直接改写共享配置节）；
  runtime/src/Runtime.php:286-307 + AutoConfigurationLoader::mergeExplicit（应用显式列出的配置类被**统一追加**到自动清单之后）
- 事实：`WebConfiguration::addMiddleware()`（WebConfiguration.php:214, 560-593）在**自己的 getDefinitions 阶段**读 `application.web.middleware`；
  `HttpClientConfiguration::createHttpClientProxy()`（HttpClientConfiguration.php:161-176）同样在 getDefinitions 阶段快照 `application.http_client`。
  当前能正常工作是因为 composer.json `extra.kuiper.configuration` 里 OtelConfiguration 恰好排在 WebConfiguration/RpcClientConfiguration 之前；
  一旦应用把这些类**显式**写进 `container.php`（会被 mergeExplicit 移出自动清单并整体后置），otel 就落在所有框架配置类之后，文档给的顺序指导实际上不成立（只是恰好仍然能跑：prepend 语义掩盖了顺序差异，而 http_client 的命名客户端会因此**拿到/拿不到**默认 middleware 出现分歧）。
- 影响：装配行为取决于清单顺序而非显式契约；新增配置类或调整顺序时埋点可能静默丢失。
- 建议：埋点挂载改为 Bean 侧 lazy 装配（如 requestHandler/rpc server Bean 创建时按 `Telemetry::isEnabled()` 决定是否 add），或提供明确的挂载扩展点；至少在文档中把"为什么顺序重要"讲清楚。

##### [minor] 环境变量表个别描述与实现有出入
- 文档：docs/modules/otel/configuration.md:64（`OTEL_INSTRUMENTATION_RPC_ENABLED` | "RPC 客户端埋点"）
- 代码：otel/src/OtelConfiguration.php:92-95（同一开关同时挂 `TraceRpcClient` **和** `TraceRpcServer`）
- 建议：表内改为"RPC 客户端/服务端埋点"。

##### [nit] Redis 埋点覆盖范围未说明
- 文档：docs/modules/otel/index.md:56（"`redis\TracingRedis`（`\Redis` 子类……）| CLIENT span（含命令名）"）暗示全命令覆盖
- 代码：otel/src/redis/TracingRedis.php 仅覆写约 30 个常用命令（get/set/del/incr/hash/list/set/zset 等），`mget`、`scan`、`rawCommand`、`expireAt`、`publish` 等都不会产生 span
- 建议：文档列出覆盖范围并说明"未覆写命令直通父类"。

#### web

##### [major] 不存在的配置项被文档当作真实功能
- 文档与代码核对：
  - `'web' => ['router_cache_path' => ...]`（docs/modules/web/routing.md:451-458、index.md:109-112、170-182）与 `ROUTER_CACHE_PATH` 环境变量（index.md:194）——`grep -rn "router_cache\|ROUTER_CACHE" src/` 零命中，框架没有路由缓存功能。
  - `application.debug`（error-handling.md:445-447、index.md:107）——无代码读取；实际起作用的是 `$_ENV['APP_DEBUG']`（WebConfiguration.php:461-477 `isDevelopmentEnvironment()`）。
- 影响：用户配置了这些键后不会有任何效果（也不会报错），还会误以为开启了路由缓存。
- 建议：删除这三处示例；若确需路由缓存，作为新需求实现。

##### [major] 全局中间件的注册方式文档写法会被静默忽略
- 文档：docs/modules/web/middleware.md:396-429（用 `#[Bean] public function webConfiguration(): array` 返回 `['web' => ['middleware' => ['global' => [...]]]]`）；index.md:170-182（`'middleware' => ['global' => [...]]`）
- 代码：真实配置键是 `application.web.middleware`（扁平类名列表），由 WebConfiguration.php:560-593 读取；
  `requestHandler()`（WebConfiguration.php:254-264）对数组元素做 `is_string ? container->get : $middleware`，嵌套数组既不是 MiddlewareInterface 也不是 callable → **静默跳过**。文档里的 `#[Bean] webConfiguration()` 则根本不写配置。
- 影响：照文档配置的"全局中间件"完全不会生效，且无任何报错。
- 建议：改为 `'application' => ['web' => ['middleware' => [App\middleware\LoggingMiddleware::class, ...]]]`，并说明"数组前面的先运行"。

##### [major] 异常→状态码映射表与实现不符
- 文档：docs/modules/web/error-handling.md:19-26
- 代码：web/src/handler/ErrorHandler.php:143-154（`determineStatusCode`：OPTIONS→200；`Slim\Exception\HttpException`→getCode()；其余→500）
- 差异：表中 `HttpRequestException` 不存在（Slim 是 `HttpBadRequestException`）；`HttpRateLimitExceededException`、`UnauthorizedException` 是 `kuiper\web\exception\` 下的类（后者并非 HttpException，状态码取决于 handlers 配置而非表格）；文档未写全限定名，`kuiper\exception\` 命名空间不存在（仓库无 src/exception 目录）。
- 建议：表格按"类全名 → 状态码来源"重写，并说明 `application.web.error.handlers` 的映射优先。

##### [major] 控制器方法注入 `ServerRequestInterface` 的承诺不成立
- 文档：controller.md:248-269、294-321、383-403；request-response.md:12-28、70-99 等（大量 `public function search(ServerRequestInterface $request)`、`update(int $id, ServerRequestInterface $request)` 示例）
- 代码：web/src/ControllerInvocationStrategy.php:30-35、61——实现 `ControllerInterface` 的控制器只把 **routeArguments 按位置**传给方法，Request 不注入；Request 的真实获取方式是 `AbstractController::getRequest()` 与 `ServerRequestHolder::getRequest()`（web/src/http/ServerRequestHolder.php:37-44）。
- 实测：`show(int $id)`（非 ControllerInterface 类）收到的是 `Slim\Psr7\Request` → TypeError。
- 建议：文档示例统一改用 `extends AbstractController` + `$this->getRequest()`，并把 `ServerRequestHolder` 写进 request-response.md。

##### [major] `#[ErrorHandler]` 的真实机制与文档完全不同（详见 2.2 W5）
- 文档：error-handling.md:32（"为控制器**或方法**添加错误处理"）、53/78/100/298/331/535/612（`onXxxException(...): array` 约定）
- 代码：web/src/attribute/ErrorHandler.php（`TARGET_CLASS`，不可重复，继承 `Component`）；
  WebConfiguration.php:355-363（把**被标注类整个实例**注册为 Slim 的 error handler，`is_callable` 不成立时静默跳过）
- 事实：文档描述的"控制器方法 `on + 异常类名` 自动接异常"这一约定在代码里不存在；
  `#[ErrorHandler]` 的正确用法是标注在一个**可调用（含 `__invoke`，签名为 Slim `ErrorHandlerInterface`）的专用 handler 组件类**上。
  实测按文档模式（`#[ErrorHandler(ErrProbeException::class)]` + `onErrProbeException(): array`），
  抛出异常后返回的是默认 500 页面，自定义方法从未被调用，也没有任何警告。
- 建议：重写该节；同时建议 `errorMiddleware()` 对"标注了 `#[ErrorHandler]` 但不可调用"的情况抛出异常而不是静默跳过（输入校验缺失，见 2.4）。

##### [minor] 文档未覆盖的公开 API（反向检查）
代码里存在、文档完全没提的配置与机制（建议补充到 index.md 的配置节）：
- `application.web.error.display / logging / include_stacktrace / handlers`（WebConfiguration.php:165-185, 328-368）——`include_stacktrace` 的 `on_trace_param`/`always`/`never` 策略与生产环境告警逻辑（WebConfiguration.php:429-478）只存在于代码；
- `application.web.rate_limit.*`（WebConfiguration.php:196-201、286-305）——`#[RateLimit]` 的限流参数实际来自这里；
- `application.web.session.*`（WebConfiguration.php:190-195、533-549）与 `CacheStoreSession` 的签名/加密密钥要求（WebConfiguration.php:135-148）；
- `RedirectException` + `HttpRedirectHandler` 的重定向机制与 `ControllerTrait::redirect()`（ControllerTrait.php:61-64）；
- `WEB_LOG_*` / `WEB_SESSION_*` / `WEB_RATE_LIMIT_*` 等全部环境变量（WebConfiguration.php:165-201）；
- `RemoteAddress`、`HealthyStatus` 中间件（web/src/middleware/）。

##### [minor] 中间件数组的键语义未说明
- 代码：WebConfiguration.php:256-258 `ksort($middlewares); array_reverse(...)`——数字键之间保持书写顺序，
  但**字符串键（如 `'auth' => Xxx::class`）在 ksort 后总是排在数字键之后**，即变成最内层中间件；
  `addMiddleware()` 追加的内置中间件用数字键。文档从没提过这个数组可以/如何用键名控制顺序。
- 建议：文档明确"推荐纯数字索引列表"，或在代码里拒绝字符串键。

### 2.2 文档代码示例正确性

**方法**：抽取 11 篇文档全部 ```php 代码块共 144 个，逐个 `php -l`；对涉及框架行为的示例另写探针脚本
（/tmp/kuiper-audit/，用真实的 `ContainerBuilder` + 组件扫描 + `AttributeProcessor` + Slim 请求分发跑通链路）
实测路由/属性/错误处理/OTel 装配。仓库自带 `tests/Documentation/WebRoutingTest.php` 会把 routing.md 全部代码块
`php -l` 一遍并**全部通过**——下表的所有问题它都发现不了。

结果：`php -l` 失败 29 个，其中**真实语法错误 15 处**（其余为无 `<?php` 的片段、HTML 模板、配置数组片段等有意为之的写法）；
运行期错误 10+ 处（语法检查不出来）。

| # | 文档:行 | 状态 | 说明 |
|---|---|---|---|
| W1 | routing.md:66,73; index.md:152 | **发现问题（blocker）** | `#[RequestMapping(path: "/contact", methods: ["GET","POST"])]`。实际构造器是 `(string\|array $mapping, string $name = '', array $method = [])`（attribute/RequestMapping.php:29-34）。实测 `Error: Unknown named parameter $path`。正确写法 `#[RequestMapping("/contact", method: ["GET","POST"])]`。注意 tests/Documentation/WebRoutingTest.php:31 里也固化了这个错误签名 |
| W2 | routing.md:118-127（`/posts/{category?}/{id?}`） | **发现问题（blocker）** | FastRoute 不支持 `{param?}` 可选段语法，实测 `GET /posts`、`/posts/tech`、`/posts/tech/5` 全部 404。正确写法 `"/posts[/{category}[/{id}]]"` |
| W3 | routing.md:137-171; controller.md:225-241; request-response.md:149-174 | **发现问题（blocker）** | "路径参数会自动转换为方法参数声明的类型（int/float/string/bool）"不成立。实测 `#[Controller] class X extends AbstractController { #[GetMapping('/w2/{id}')] show(int $id) }` 请求 `/w2/123` → `TypeError: Argument #1 ($id) must be of type int, string given`（ControllerInvocationStrategy.php:61 是调用点，其文件 `declare(strict_types=1)` 决定不做类型强转；控制器文件是否 strict_types 无关）。文档的"支持 int/float/bool 转换"整节需要重写或删掉 |
| W4 | index.md:22-46; controller.md:11-37、146-213、687-701; request-response.md:全文示例 | **发现问题（blocker）** | "返回 array/string 自动转 JSON"不成立。实测两类失败：非 `ControllerInterface` 控制器（文档示例全部如此）→ `TypeError: Return value must be of type Psr\Http\Message\ResponseInterface, array returned`；即使 extends AbstractController，返回数组同样 TypeError（invokeAction 只接受 null/ResponseInterface，ControllerInvocationStrategy.php:63-70）。仓库真实用法见 examples/src/IndexController.php（extends AbstractController、返回 void、写 `$this->getResponse()`）。文档约 60% 的示例属于此模式 |
| W5 | error-handling.md:32-117、523-632; middleware.md:184-212 | **发现问题（blocker）** | 三个层面全错：① 方法级 `#[ErrorHandler(...)]`（error-handling.md:64,611）实测 `Error: Attribute "kuiper\web\attribute\ErrorHandler" cannot target method (allowed targets: class)`；② 同类重复标注（error-handling.md:523-524）实测 `Error: ... must not be repeated`；③ `onXxxException(): array` 约定不存在（见 2.1）。文档应改为：`#[ErrorHandler(X::class)]` 标注在一个实现 `__invoke(ServerRequestInterface, Throwable, bool, bool, bool): ResponseInterface` 的组件类上 |
| W6 | controller.md:559,601,621,715,723; error-handling.md:58,106,306,543,743; middleware.md:202; request-response.md:50,228,281,342,374 | **发现问题（blocker）** | `return ['error' => 'User not found'], 404;` 这类"元组返回"是 **PHP 语法错误**（php -l 失败，共 15 处）。仓库也没有 `response()` 辅助函数（controller.md:475）、没有返回数组转状态码的机制；正确做法是返回 `ResponseInterface`（如 ControllerTrait::json + withStatus，或抛 Slim HttpException） |
| W7 | middleware.md:47 | **发现问题（blocker）** | `#[CsrfToken]` 无参使用 → 实测 `ArgumentCountError: Too few arguments ... exactly 1 expected`（attribute/CsrfToken.php:19 `bool $repeatOk` 无默认值）。`middleware.md:279` 的 `#[CsrfToken(priority: 100)]` → `Error: Unknown named parameter $priority`。另外 middleware.md:39 `use kuiper\web\attribute\_controller;` 是不存在的类名笔误（导致整个示例的 `#[Controller]` 解析失败） |
| W8 | middleware.md:162,169,228,643,673 | **发现问题（blocker）** | `#[RateLimit(limit: 100, window: 60)]` / `#[RateLimit(100, 60)]` → 实测 `Error: Unknown named parameter $limit`。`attribute/RateLimit.php:21-24` 只接受 `int $priority = 512`；limit/window 实际来自 `application.web.rate_limit` 配置（WebConfiguration.php:196-201）。文档应改为展示配置示例 |
| W9 | middleware.md:137（`#[PreAuthorize(anyAuthorities: ['ADMIN','SUPER_ADMIN'])]`） | **发现问题（blocker）** | `requiredAuthorities` 是必填参数，实测 `ArgumentCountError: Argument #1 ($requiredAuthorities) not passed`。需要"任一权限"时也应传 `requiredAuthorities: []`（attribute/PreAuthorize.php:25-30） |
| W10 | testing.md:11-38 | **发现问题（blocker）** | `use kuiper\TestCase;` + `use PHPUnit\Framework\TestCase;` 同名导入，实测 `Fatal error: Cannot use PHPUnit\Framework\TestCase as TestCase because the name is already in use`。全文 `extends TestCase` 时命名空间会歧义；`testing.md:255` 的 `use kuiper\di\ContainerInterface` 指向不存在的类（应为 `Psr\Container\ContainerInterface`） |
| W11 | testing.md:69-75、211-305、477-527、590-827 | **发现问题（blocker）** | 全篇 `$this->getContainer()` —— `kuiper\TestCase` 是空基类（tests/TestCase.php），没有 `getContainer()` 方法；`testing.md:53-67` 的 Runtime 示例里 `class WebTest extends TestCase` 未导入任何 TestCase（php -l 通过但运行期 `Class 'tests\web\TestCase' not found`）；`assertEquals(404, $response[1] ?? 200)` 这类"数组元组响应"断言依赖 W6 的错误语法 |
| W12 | routing.md:269-295（嵌套控制器分组） | **发现问题（blocker）** | 两层都错：① `#[Controller] abstract class AdminController` 使应用启动即抛实测 `InvalidAttribute: Cannot use kuiper\di\Component attribute on ...: it is an abstract class`（ComponentDefinitionSource.php:45）；② 改成非 abstract 后，父类上的 `#[RequestMapping('/admin')]` **不会**被子类继承（`ReflectionClass::getAttributes()` 不含父类属性，AttributeProcessor.php:58），实测 `/admin/members` 404、`/members` 200。文档的"通过继承实现路由分组"整节应删除 |
| W13 | routing.md:214-224; views.md:280-286、346-350、368-410 | **发现问题（major）** | Twig 函数 `url_for`、`flash`、`url` 未在框架中注册（`grep -rn "addExtension\|TwigFunction" web/src/` 零命中，TwigView 只是薄封装）。照抄模板会抛 `Unknown function`。`url()` 一节（views.md:293-332）恰好演示了自定义扩展的做法，但前文没有说明"必须先注册" |
| W14 | index.md:31-48（快速开始） | **发现问题（major）** | 与 W4 同源：`index(): string` / `greet(string $name): string` 两个方法都会 TypeError；`"访问 http://localhost:8000/ 将显示 Hello, Kuiper!"` 没有对应任何可运行入口（仓库无 src/Application.php，入口是 runtime） |
| W15 | error-handling.md:35-85、119-143 | **发现问题（major）** | `UserNotFoundException extends HttpException` 构造器写 `parent::__construct(404, "msg")`（error-handling.md:133-143）——Slim `HttpException::__construct(ServerRequestInterface $request, string $message = '', ...)` 第一个参数是 **request 对象**。tests/integration/web/fixtures/UserNotFoundException.php 为迁就文档把 fixture 写成了 `RuntimeException`+code 404（见 2.3），说明集成测试也是按错误文档写的 |
| W16 | error-handling.md:217-287 | **发现问题（major）** | "注册全局错误处理器"示例用 `#[Bean] public function errorMiddleware(): array` 返回配置数组——这会以数组**覆盖框架的 `errorMiddleware` Bean**（同名校验在 ConfigurationDefinitionLoader 中不存在），容器取 ErrorMiddleware 时直接崩。真实机制是 `application.web.error.handlers`（WebConfiguration.php:180-184, 344-354）或 `#[ErrorHandler]` 组件 |
| — | views.md 全文、configuration.md（otel）、index.md（otel）、ip-server-example.md:52-133 | **静态检查通过 / 已执行验证通过** | views.md:28-66（ViewAwareInterface 自动注入、engine 选择表 vs WebConfiguration.php:224-230）、views.md:446-470（view 配置表 vs twigView()/phpView() 实现）与代码一致；PhpView 构造参数（views.md:120-127 vs PhpView.php:32-37）与 `$__helpers` 六个静态方法（views.md:139-147 vs ViewHelpers.php）一致。otel 的 configuration.md:8-43 配置树、configuration.md:104-133 容器装配、index.md:105-137 本地栈（deploy/otel/docker-compose.yml 端口 4317/4318/8428/9428、deps profile 13306/16379、victoria-traces `-httpListenAddr=:9428` 与 collector-config.yaml:31 `/insert/opentelemetry`）逐项核对一致。configuration.md:137-153 手动埋点示例的 API（`Telemetry::isEnabled()/getInstance()/tracer()->spanBuilder()->startSpan()->activate()`）全部存在 |

补充说明（otel 的 ip-server-example.md）：业务示例引用的 `IpServantImpl`、`QueryIpCommand` 属外部项目，本仓库无法执行，
签名层面的关键依赖（`Telemetry::meter()->createCounter()`、`SpanKind::KIND_INTERNAL`、`StatusCode::STATUS_ERROR`、
`RpcResponseException`）在仓库内均存在且用法正确 → **静态检查通过（未执行，外部项目不可达）**。

### 2.3 测试覆盖

实测：`./vendor/bin/phpunit tests/otel` → **OK (35 tests, 126 assertions)**；
`./vendor/bin/phpunit tests/web tests/integration/web` → **OK, but there were issues! (240 tests, 650 assertions, PHPUnit Deprecations: 2)**（"issues" 仅为会话打印，非失败）；
`./vendor/bin/phpunit tests/Documentation` → OK (10 tests, 1 skipped)。

#### otel 覆盖缺口

##### [major] `OtelConfiguration` 的装配链路零测试
- 现有测试：otel/tests/ 共 9 个文件，覆盖 TelemetryOptions（校验/默认值/env 解析）、4 个埋点中间件、RedisTracer、TraceDbQuery、flush、metrics——**没有**任何测试覆盖"环境变量 → Bean 注册 → middleware/listeners 挂载 → `application.web.middleware` / `application.rpc.*` 改写"这条主链路。
- 后果：2.1 的 blocker（`\Redis` Bean 在 OTel 关闭时崩）正是发生在这条链路上，现有测试无法发现。
- 建议：补一个容器级测试（参照本次审核用的探针：`CacheConfiguration`+`OtelConfiguration` 组装后断言 `\Redis` 可解析、middleware 列表正确），至少覆盖 enabled/disabled × instrumentation 开关 4 种组合。

##### [minor] 其余未测的公开类
- `OtlpExporterFactory`（endpoint 路径补全规则、protocol 校验、headers 透传——`resolveEndpoint()` 的三个分支都值得测）；
- `ProviderFactory`（Resource 属性、采样器组合）；
- `MetricScheduler`（tick 惰性节流、intervalMs<=0、异常吞掉路径）；
- `TraceRpcClient`（TraceRpcServer 有 5 个用例，client 侧 0 个）；
- `TracingRedis`（RedisTracer 有测试，但子类的命令覆写/透传零测试）；
- `CacheConfiguration::redis()` 与 `TracingRedis` 的替换组合（跨模块集成）。

#### web 覆盖缺口与质量问题

##### [major] `composer test:unit` / `test:integration` 引用不存在的 testsuite
- composer.json:57-58 定义 `test:unit: vendor/bin/phpunit --testsuite unit`、`test:integration`；phpunit.xml 只有一个 `Test Suite`。
- 实测 `./vendor/bin/phpunit --testsuite unit` → "No tests executed!" 且**退出码 0**。
- 影响：CI 上这两个脚本永远绿灯，且什么都没跑。
- 建议：phpunit.xml 拆出 unit/integration suites（tests/web、tests/http 等为 unit；tests/integration、tests/runtime 为 integration）。

##### [major] tests/integration/web 的大量"概念测试"没有测到框架
- 证据：tests/integration/web/MiddlewareTest.php:320-330 `testMiddlewarePriorityConcept` 断言 `assertLessThan(200, 100)`（只验证 PHP 比较运算符）；:373-391 `testMiddlewareComposability` 断言本地数组 count==3；tests/integration/web/RoutingTest.php:21-100 用 `preg_match` 模拟参数提取/类型转换（`$id = (int) $idString`），完全没有触碰 `AttributeProcessor`/`ControllerInvocationStrategy`——因此 2.2 的 W2/W3 路由行为缺陷测试全绿。
- tests/integration/web/ViewsTest.php:106-260 多数是"概念断言"（templateInheritanceConcept、viewComponentConcept 等）。
- tests/integration/web/ErrorHandlingTest.php 的 fixtures（UserNotFoundException 用 `RuntimeException`+code 404）与 2.2 W15 的错误文档同源，测的是文档的错误写法而不是 Slim 的真实异常模型。
- 建议：这些"验证文档示例"的测试要么改成真走容器/路由链路的集成测试，要么删除；fixture 对齐 Slim `HttpException` 构造器。

##### [minor] 无直接测试的公开行为
- `AttributeProcessor`：类级 `#[RequestMapping]` 前缀、多 mapping + name 冲突抛错（AttributeProcessor.php:112-116）、方法/类级 middleware factory 的优先级 usort（AttributeProcessor.php:137-144）——AttributeProcessorTest 只测了空扫描与幂等；
- `ControllerInvocationStrategy`：ControllerInterface 分支的位置参数传递、`initialize()` 返回 Response 短路、返回非法值抛错（ControllerInvocationStrategyTest 存在，但只覆盖部分，未覆盖"route arg 是 string 而方法签名是 int"这一真实崩点）；
- `WebConfiguration::addMiddleware()` 的组装与顺序（HealthStatus/AccessLog/ErrorMiddleware/BodyParsing/Session 的插入规则）；
- `attribute\*` 中间件工厂（CsrfToken/LoginOnly/PreAuthorize/RateLimit 的 create()）；
- `Session` 中间件、`HealthyStatus`、`LoginOnly`；
- `ErrorHandler::determineContentType` 的 Accept 头协商、`IncludeStacktrace` 策略（含生产环境 `@trigger_error` 告警分支）。

### 2.4 Clean Code

（`./vendor/bin/phpstan analyse src/otel src/web` → No errors；`./vendor/bin/php-cs-fixer fix --dry-run src/otel` → 0/17、`src/web` → 0/93。静态检查现状良好，无历史遗留需要区分。）

##### [major] 错误路径静默吞掉、无有效告警
- `WebConfiguration::errorMiddleware()`（WebConfiguration.php:344-354, 359-363）：`application.web.error.handlers` 与 `#[ErrorHandler]` 组件若不是 callable/字符串，**静默跳过**——本次审核正是靠这个特性复现了 2.1 的文档失真（配置了 handler 却无声失效）。建议对非 callable 抛 `\InvalidArgumentException`（输入校验缺失：配置值是边界输入）。
- `MiddlewareTest` 的中间件列表同模式（WebConfiguration.php:259-264）。

##### [minor] 直接使用 `error_log()`，绕过框架日志体系
- otel/src/MetricScheduler.php:75、otel/src/event/TraceDbQuery.php:57（实测运行 TraceDbQueryTest 时即可在 stdout 看到该 error_log 输出）。框架已有 `LoggerFactoryInterface`/`LoggerAwareInterface`（web/src/handler/ErrorHandler.php 就用了），这两处应注入 logger 并落到 `application.logging`。

##### [minor] 硬编码
- `ProviderFactory::TRACE_SCHEDULE_DELAY_MS = 5000`（ProviderFactory.php:37）不可配，文档也没有提；
- tracer scope 名 `'kuiper.http'/'kuiper.rpc'/'kuiper.db'/'kuiper.redis'` 与 rpc system `'jsonrpc'` 分散硬编码在 4 个埋点类里（TraceDbQuery.php:75、TraceRpcClient.php:68、TraceRpcServer.php:66、RedisTracer.php:59），调正采样/检索时需要全局搜索；
- `TraceDbQuery::MAX_STATEMENT_LENGTH = 1000`（TraceDbQuery.php:40）不可配。

##### [minor] 重复代码
- `TraceRpcClient::process` 与 `TraceRpcServer::process` 约 60 行几乎逐行相同（span 构建/错误处理/finally detach/recordMetric），`recordMetric`、`shortClassName` 各有一份近拷贝（TraceRpcClient.php:114-134、TraceRpcServer.php:110-138）；可抽 `AbstractRpcTraceMiddleware`。
- `OtelConfiguration` 的四个 `prependWebMiddleware/pushHttpClientMiddleware/pushRpcMiddleware/pushRpcServerMiddleware`（OtelConfiguration.php:250-326）是"读配置节→判重→写回"的同构循环，可合并为一个带 dot-path 参数的辅助方法。
- `TelemetryOptions::boolValue/intValue/floatValue` 的宽松解析是刻意的 env 兼容设计（有测试），不算问题。

##### [minor] web 模块
- `ErrorHandler::determineContentType()`（ErrorHandler.php:165-201）是从 Slim 4 ErrorHandler 拷贝的 bare-bones 内容协商——与 Slim 自身实现重复，Slim 升级时不会跟随；建议标注来源或直接依赖 Slim 的实现。
- `WebConfiguration.php` 600 行、`getDefinitions()` 约 82 行（WebConfiguration.php:151-233）、`addMiddleware()` 的 AccessLog 插入分支（WebConfiguration.php:568-584）嵌套较深；未超 800 行红线，但按 owner 全局规范属于应拆分的边缘。

##### [nit] 命名
- `Telemetry::isStarted()` 与 `Telemetry::isEnabled()` 语义几乎相同（一个实例方法、一个静态短路），容易误用；`TelemetryMetrics::recordHttpServerRequest` 被 TraceRpcServer 用来记 RPC 耗时，方法名与用途不符（见 2.5）。

### 2.5 设计审核

#### otel（总体评价：设计干净，责任划分清晰）

**做得好的：**
- `TelemetryOptions` 不可变、构造期完成全部校验并抛可读异常（TelemetryOptions.php:19-104），是全仓库配置对象的范本；
- "零开销短路"在所有 7 个埋点入口一致落地（`Telemetry::isEnabled()` 先行，TraceWebRequest.php:50、TraceGuzzleRequest.php:67、TraceRpcClient.php:57、TraceRpcServer.php:55、RedisTracer.php:51、TraceDbQuery.php:50、TelemetryMetrics.php:112）；
- `MetricScheduler` 的"惰性节流 + shutdown 兜底"与 `FlushTelemetryOnRequest` 挂 `RequestFinished`（FlushTelemetryOnRequest.php）解决了 PHP 无常驻定时线程的真实问题，文档解释到位；
- `Telemetry` 门面用静态实例覆盖"无法走 DI 的埋点场景"，类注释写明了动机与取舍（Telemetry.php:24-32）；
- 与 `src/runtime` 的协作只依赖事件（`FlushTelemetryOnRequest` 监听 `RequestFinished`），无反向依赖。

**问题：**

##### [major] RPC 埋点复用了 HTTP 指标名，语义错位
- `TraceRpcClient::recordMetric` 调 `TelemetryMetrics::recordHttpClientRequest`（TraceRpcClient.php:123-126）、`TraceRpcServer` 调 `recordHttpServerRequest`（TraceRpcServer.php:119-122），把 RPC 耗时记进 `http.client.request.duration` / `http.server.request.duration`，维度却是 `rpc.service` 等——监控侧按指标名做 HTTP 分析时会被 RPC 数据污染，且 index.md 的指标清单（index.md:139-153）没有 RPC 维度，与实现不符。
- 建议：增加 `rpc.client.duration` / `rpc.server.duration` 指标，或明确文档"RPC 复用 http 指标名"。

##### [major] cache → otel 的反向耦合（blocker 的根源）
- `CacheConfiguration`（cache 模块）import `kuiper\otel\redis\{RedisTracer,TracingRedis}` 并探测容器（CacheConfiguration.php:32-33, 117-125）——底层模块依赖可观测模块，方向可疑；且探测方式（`has()`）不成立。见 2.1 blocker 的建议：改为 OtelConfiguration 启用时写 `application.redis.class` 配置，把耦合改到配置层。

##### [minor] Provider 的幂等与关闭时机
- `Telemetry::shutdown()` 由 `register_shutdown_function` 注册（OtelConfiguration.php:147-149），单进程单 Bean 下幂等安全；但 Bean 工厂里的副作用（`setInstance` + shutdown 注册）意味着每次容器重建都会多注册一个 shutdown 回调——测试/多容器场景（如长驻 worker 里重建容器）会累积。`Telemetry::setInstance(null)` 之后的请求会让所有埋点静默短路（`isEnabled()` 返回 false），没有任何告警。

#### web（问题集中在调用约定）

##### [major] `ControllerInvocationStrategy` 的两条调用路径行为完全不同且未文档化
- 实现 `ControllerInterface` 的控制器：只传 routeArguments（位置参数，均为 string），Request 通过 `ServerRequestHolder`/`getRequest()` 获取，返回 null/ResponseInterface（ControllerInvocationStrategy.php:30-35, 40-71）；
- 非 ControllerInterface 的 callable：`$callable($request, $response, ...args)`（ControllerInvocationStrategy.php:34）——第一个参数永远是 Request，因此文档中所有带类型化路径参数的"普通类控制器"都必崩。
- 2.2 的 W3/W4 全部源于这两条路径的隐式约定。建议：a) 为 routeArguments 增加按方法签名类型的转换（同时兑现文档承诺）；b) 对无法满足签名的调用抛出带定位信息的异常，而不是让 TypeError 冒到 500。

##### [minor] `#[ErrorHandler]` 与 Slim ErrorMiddleware 的拼接依赖 `is_callable` 检查
见 2.4 第一条；这是 web 模块错误处理体系里唯一没有类型保障的接缝。

##### [minor] 视图/控制器 trait 拆分合理，但 `ControllerTrait` 未被 `AbstractController` 组合
- `ControllerTrait::json()/render()/getSession()` 对文档用户是"继承 AbstractController 就有"的直觉（controller.md 全篇如此写），实际必须手动 `use ControllerTrait`（views.md:52 的示例是对的，controller.md 没有）。
  实测：`extends AbstractController`（不带 trait）调用 `$this->json()` → `Call to undefined method`。

---

## 三、值得肯定的做法

1. **otel 的测试范式**：用 `InMemoryExporter` + `SimpleSpanProcessor` 断言真实导出的 span（otel/tests/TraceWebRequestTest.php:36-45 等），而不是 mock 自己；`TraceRpcServerTest` 覆盖了 upstream traceparent 接续、response error、handler 抛异常、disabled 直通四条路径。
2. **`TelemetryOptions`** 的不可变 + 构造期校验 + 中文可读异常（含出错的环境变量名提示），以及对应的负路径测试（TelemetryOptionsTest 5 个 throws 用例）。
3. **部署即文档**：deploy/otel/docker-compose.yml 的注释、端口、VictoriaTraces 的 `-httpListenAddr=:9428` 与文档/collector-config.yaml 三方一致，configuration.md「接入时的注意事项（坑）」一节（php -S 的 variables_order、EventConfiguration 依赖、连接池）都是真实踩坑记录，价值很高。
4. **web 的 views.md 与 otel 的 configuration.md** 明显经过修订（vs 其余 web 文档），描述与代码逐条可对上——说明仓库有能力把文档写准，问题文档属于历史遗留未同步。
5. `phpstan`（level 配置见 phpstan.neon）与 php-cs-fixer 在两个模块上零错误、零待修复。

## 四、待确认

1. **VictoriaTraces 查询 API**：index.md:124-127 的 `/select/jaeger/api/services`、`/api/traces?start=<微秒>` 与 VictoriaTraces v0.13 实际接口的兼容性——本机没有该服务，无法实测。
2. **`examples/otel-demo/`（README.md + server.php）**：文档称端到端可跑，本次未启动 docker 栈执行（超出审核环境），仅确认文件存在且引用路径正确。
3. **ip-server-example.md 引用的外部项目**（`IpServantImpl`、`QueryIpCommand`、`<kuiper-otel-worktree 路径>` 的 composer path repository 写法）：外部仓库不可达，仅核对了其中出现的框架 API 签名。
4. **Slim 4.15.3 的 `RequestHandlerInvocationStrategyInterface` 合同**：本次以 vendor 内实际代码为准（vendor/slim/slim 4.15.3），若后续升级 Slim，`ControllerInvocationStrategy` 的两条调用路径需要重验。
5. **`composer extra.kuiper` 自动装配清单在下游应用中的实际生效顺序**：审核基于 Runtime.php 的合并逻辑推断（auto 在前、显式在后），未在真实下游项目容器上断点验证。

## 五、本次审核执行过的验证命令汇总

| 命令 | 结果 |
|---|---|
| `./vendor/bin/phpunit tests/otel` | OK (35 tests, 126 assertions) |
| `./vendor/bin/phpunit tests/web tests/integration/web` | OK (240 tests, 650 assertions, 2 deprecations) |
| `./vendor/bin/phpunit tests/Documentation` | OK (10 tests, 1 skipped) |
| `./vendor/bin/phpunit --testsuite unit` | No tests executed!（退出码 0） |
| `./vendor/bin/phpstan analyse src/otel src/web` | [OK] No errors |
| `./vendor/bin/php-cs-fixer fix --dry-run src/otel` / `src/web` | Found 0 of 17 / 0 of 93 files |
| 144 个文档 php 代码块 `php -l`（临时脚本 /tmp/kuiper-audit/extract_blocks.py） | 29 失败，其中 15 处为真实语法错误（见 2.2 表 W6 等） |
| 路由探针（真实 ContainerBuilder+AttributeProcessor+Slim 分发）：`/users`、`/users/123`、`/posts`、`/posts/tech`、`/posts/tech/5`、`/users2/{id:[0-9]+}`、`/api/v1/users`、`/admin/members`、`/w2/123`、`/err-probe` | W2/W3/W4/W9/W12 全部复现（404/TypeError/500） |
| 属性构造探针（直接 `new` 各 attribute 的文档签名） | W1/W5/W7/W8/W9 的 Error 全部复现 |
| OTel 装配探针（enabled/disabled × instrumentation 开关，断言 middleware/listeners/`\Redis` Bean） | blocker 复现；enabled 时 TraceWebRequest/TraceGuzzleRequest/TraceDbQuery/FlushTelemetryOnRequest/TraceRpcServer 均正确挂载 |
