# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.


## 仓库布局与文档维护

本仓库是**唯一的开发来源**，采用 monorepo 布局：每个组件一个独立包（`<包>/src/`，
各自 `composer.json`，可拆包发布到 `kuiper-framework/<包>`），测试在 `<包>/tests/`。

- **文档**：`docs/`（VitePress），与代码同仓。改文档后推 `v0.9`，
  `Deploy Docs` workflow 会构建并把产物推送到
  [kuiper-framework.github.io](https://github.com/kuiper-framework/kuiper-framework.github.io)，
  由 Pages 的分支模式发布到 https://kuiper-framework.github.io/
- **文档中的源码链接**统一指向本仓库的包路径：
  `https://github.com/kuiper-framework/kuiper/blob/v0.9/<包>/src/…`
- **PHPDoc 泛型尖括号**（`iterable<string, mixed>`）在正文里必须转义，
  否则 VitePress 的 Vue 编译器会把它当成 HTML 标签导致构建失败；
  API 文档由 `composer docs:api` 生成，生成器已统一转义
- `docs/reviews/`、`docs/ideas/`、`docs/superpowers/` 是内部归档，
  通过 `.vitepress/config.ts` 的 `srcExclude` 排除出构建


## 项目概述

Kuiper 是一个现代化的 PHP 微服务框架，类似 Spring Boot 的开发体验。框架基于 PSR 标准实现，大量使用 PHP 8 Attribute 进行配置。

**要求**: PHP 8.2+（`composer.json` 约束 `php: ^8.2`）
**文档**: https://kuiper-framework.github.io/
**v0.8 → v0.9 迁移说明**: `docs/guide/migration-v0.9.md`（破坏性变更、已删除类、无需改动的部分）


## Monorepo 包清单

根 `composer.json` 用 psr-4 把每个包映射到 `kuiper\<命名空间>\` → `<包>/src/`，
并用 path repository（`symlink: true`）把各包软链进 `vendor/`。共 17 个包：

| 包 | 命名空间 | 说明 |
|----|----------|------|
| `cache/` | `kuiper\cache` | PSR-16 / PSR-6 缓存 |
| `console/` | `kuiper\console` | Symfony Console 装配 |
| `db/` | `kuiper\db` | 数据库、查询构造器、连接池 |
| `di/` | `kuiper\di` | 依赖注入容器、组件扫描 |
| `event/` | `kuiper\event` | 事件分发 |
| `helper/` | `kuiper\helper` | 配置、Composer 元数据、`env()` 等工具函数 |
| `http-client/` | `kuiper\http\client` | HTTP 客户端代理 |
| `logger/` | `kuiper\logger` | Monolog 封装 |
| `otel/` | `kuiper\otel` | OpenTelemetry 埋点 |
| `reflection/` | `kuiper\reflection` | 类型解析、DocBlock 解析 |
| `resilience/` | `kuiper\resilience` | 重试、熔断、限流等弹性组件 |
| `rpc/` | `kuiper\rpc` | JSON-RPC / TARS RPC 客户端与服务端 |
| `runtime/` | `kuiper\runtime` | Symfony Runtime 入口、请求生命周期 |
| `serializer/` | `kuiper\serializer` | 序列化与类型校验 |
| `swoole/` | `kuiper\swoole` | Swoole 连接池、协程、并发原语 |
| `web/` | `kuiper\web` | Slim 4 Web 层 |
| `task/` | `kuiper\task` | 后台任务（swoole / 进程文件 / beanstalkd / db / redis 驱动、capability 投递选项、任务队列与处理器分发、多端点故障转移与消费编排池、otel 埋点） |

新增包时必须同时补齐下列几处，缺一处就会静默失效：

1. 根 `composer.json` 的 `autoload.psr-4` 与 `autoload-dev.psr-4`
2. 根 `composer.json` 的 `repositories`（path，`symlink: true`）——**目前是休眠声明**：
   根包并未 `require` 任何 `kuiper/*`，composer 因此不会创建 `vendor/kuiper/*` 软链。
   只有当根包（或以本仓为 path 仓库的项目）`require "kuiper/<包>:*"` 时才真正生效
3. `phpunit.xml` 的 `unit` testsuite 目录与 `<source><include>`
4. `phpstan.neon.dist` 的 `paths`、`.php-cs-fixer.dist.php` 的 finder

**代码来源**：本仓库即 v0.9 的唯一来源，不再从 `../kuiper-v9` 同步。


## 包依赖分层与约束

17 个包的 composer 依赖必须保持**无环**，否则 require 任何一个模块都会传递装上
整个框架（历史上任一包的传递闭包都是 13/16）。当前分层（自底向上）：

```
L0 helper（无依赖）
L1 event（事件总线 + TelemetryFlushable 冲刷标记）
L1 reflection（psr/cache、php-parser、phpstan/phpdoc-parser）
L1 logger（monolog、psr/log）
L2 di（→ helper、reflection）
L2 swoole（→ di、helper、reflection、psr/log）
L2 serializer（→ di、helper、reflection）
L3 cache（→ di、helper、swoole、psr/*）
L3 db（→ di、event、helper、logger、reflection、serializer、swoole）
L3 rpc（→ di、event、helper、reflection、runtime、serializer、swoole、web）
L4 otel（→ di、event、helper）——纯 OpenTelemetry 封装，不依赖被观测包
L4 runtime（→ cache、di、event、helper、logger）——runner 不硬依赖 task 等扩展组件，靠 SwooleServerExtension 接口 + 容器探测接入
L4 web / http-client / resilience / console
L5 task（→ di、event、helper、logger、runtime）——实现 runtime 的 SwooleServerExtension 接口，SWOOLE_TASK_WORKER_NUM=0 时不注册任何定义；pheanstalk / kuiper/db / (ext-redis 或 predis) 为 suggest（beanstalkd / db / redis 驱动显式选择时才要求；redis 连接复用容器 \Redis bean 或按 TASK_REDIS_* 自建，不依赖 kuiper/cache）；task-worker-pool 多进程消费编排（beanstalkd 多实例形态）与 TaskTelemetry 埋点（kuiper/otel suggest + class_exists 探测）
```

规则与已知例外：

- **下层不得反向依赖上层**
- **埋点跟随被观测方**：`TraceDbQuery` 在 db 包、`TraceRpcClient/TraceRpcServer` 在 rpc 包，
  它们用 `suggest` 声明 kuiper/otel（不硬依赖），靠 `#[ConditionalOnClass]` + 环境变量
  开关按需装配；otel 包本身只保留 Telemetry/exporter 等零 kuiper 依赖的实现
- **可选集成不写进 composer 依赖**：如 cache 的 Redis 埋点、runtime 的 telemetry 冲刷，
  通过「上层注册 / 运行时探测」实现
- `di ↔ reflection` 是唯一保留的双向依赖：di 的组件扫描需要 reflection 的类型解析，
  reflection 的 `ReflectionConfiguration` 要实现 di 的 `DefinitionConfiguration`；
  两者都是底层包，闭包各 3，不再扩散
- 新增依赖前先跑闭包检查，确认没有把某个包的可达集合扩大一圈

## 常用开发命令

根目录提供 `Justfile`，`just`（或 `just --list`）可查看全部任务，等价于下列 composer 脚本：

```bash
just test          # 全量（lint + phpunit）
just verify        # 发布前校验：lint + cs 检查 + composer 同步校验 + 全量测试
just split         # 拆分并推送各包到拆包仓（BRANCH=v0.9 可改目标分支）
just publish v0.9.0  # 完整发布：校验 → 打 tag → 拆分推送 → 拆包仓打 tag
just composer-normalize  # 同步 + 规范化各 composer.json（键序/排序）
```

### composer.json 维护

`bin/composer-json-fixer` 是唯一的 composer.json 维护工具（根文件 + 16 个子包）：

```bash
php bin/composer-json-fixer              # 同步：根 autoload / 配置清单以子包为准
php bin/composer-json-fixer --normalize  # 同步 + 规范化：按 composer schema 排顶层键序，
                                         #   排序 require/require-dev/keywords/psr-4
php bin/composer-json-fixer --check      # 校验是否已同步且已规范化（CI 用，退出码 1）
php bin/composer-json-fixer --dry-run    # 只看将要发生的变更
```

- 根 `autoload-dev` 里 `kuiper\` → `tests/` 由脚本内的 `ROOT_PSR4` 常量登记——
  它不属于任何子包，靠子包声明无法推导，删除子包声明时仍需保留
- 写文件走「临时文件 → `composer validate` → rename」的原子路径
- 根 `composer.json` 已开启 `config.sort-packages`，`composer require` 不会打乱依赖顺序
- 规范化后 `require` 内部按「平台包（`php`/`ext-*`/`lib-*`）优先、其余字母序」排列

**发布已接入 CI**：`.github/workflows/split-release.yml`
- 推 `v0.9` 分支 → 自动拆分并推送各拆包仓的分支（packagist 的 `dev-v0.9` 随之更新）
- 推 `vN.N.N` tag → 自动拆分 + 给各拆包仓打同名 tag（packagist 出稳定版）
- 也可 `workflow_dispatch` 手动指定包/分支/是否打 tag/是否重打 tag
- 依赖 org secret `SPLIT_TOKEN`（对 kuiper-framework 全部仓库有 contents:write 的 PAT）；
  packagist 侧由各拆包仓的 webhook 自动抓取，无需额外配置

### 测试
```bash
# 全量（lint + phpunit）
composer test

# 只跑单元测试 / 集成测试
composer test:unit
composer test:integration

# 不加载 Swoole 扩展跑单元测试
composer test:without-swoole

# 覆盖率
composer test:coverage

# 单个测试文件
./vendor/bin/phpunit di/tests/ConfigurationTest.php

# 单个测试方法
./vendor/bin/phpunit --filter testMethodName <包>/tests/path/to/Test.php
```

本地跑真实 DB/Redis 集成测试（MySQL 8 / PostgreSQL / Redis 由 docker compose 提供，
端口 23306 / 25432 / 26379 避开常用端口，密码默认 `root` / `kuiper_test`，可用
`KUIPER_TEST_MYSQL_PASS` / `KUIPER_TEST_PGSQL_PASS` 覆盖；端口已有可用 Redis 时自动复用）：

```bash
just test-integration-local   # 一键：起容器 + 注入 KUIPER_TEST_* + 跑全量 integration
just integration-up           # 只起容器（依赖见 tests/integration/{db,cache}/docker-compose.yml）
just integration-down         # 停止并移除容器
```

协程路径测试另需在 Swoole 协程上下文内跑 PHPUnit（`coroutine_enabled/` 下的用例
守卫 `Coroutine::isEnabled()`，普通形态一律 skip）：

```bash
php tests/run-with-coroutine.php --no-coverage tests/integration/swoole/
```


### 代码质量
```bash
# 静态检查（PHPStan level 9，paths 为各包 src/）
composer lint

# 自动修复代码风格问题
composer fix

# 检查代码风格（不修改文件）
./vendor/bin/php-cs-fixer fix --dry-run --diff
```

### 文档
```bash
composer docs:dev     # 本地起 VitePress（cd docs && npm run dev）
composer docs:build   # 构建静态站
composer docs:api     # 生成 API 文档（scripts/generate-api-docs.php → docs/api/）
```

> `composer docs:api` 扫描各包 `src/` 生成 `docs/api/{attributes,interfaces,exceptions}.md`，
> 输出目录可用 `--out=<路径>` 覆盖（默认 `docs/api`）。


## 项目架构

### 应用启动流程（v0.9）

v0.8 的 `kuiper\Application::create()` 已移除，改由 Symfony Runtime 体系接管：

1. **入口**：应用项目的 `public/index.php` 返回一个 `ContainerInterface` 闭包
   ```php
   require_once dirname(__DIR__, 1).'/vendor/autoload_runtime.php';

   return function (ContainerInterface $container) {
       return $container->get(RequestHandlerInterface::class);
   };
   ```
2. **Runtime**：`kuiper\runtime\Runtime`（`runtime/src/Runtime.php`）继承
   `SymfonyRuntime`，负责加载配置、构建容器、挑选 runner
   - `getContainer()` → `createContainer()`：读 `composer.json` 的
     `extra.kuiper.config-file`（缺省用 `APP_CONTAINER_CONFIG`）拿到容器配置，
     合并自动装配清单后交给 `ContainerBuilder`
   - `getRunner()`：按 `SERVER_MODE` 环境变量选择 runner
     - `php` / 未设置 → `Psr15Runner`（php-fpm、php -S）
     - `swoole` → `SwooleHttpRunner`（需 ext-swoole，worker 内重建 handler）
     - `frankenphp` → `FrankenPhpWorkerRunner`
3. **自动装配**：`AutoConfigurationLoader`（`runtime/src/AutoConfigurationLoader.php`）
   聚合根 `composer.json` 与 `vendor/composer/installed.json` 中各包的
   `extra.kuiper` 声明（`configuration` 配置类清单、`component-scan` 扫描命名空间），
   应用 `container.php` 显式列出的排在后面并从自动清单中去除。
   设 `AUTO_CONFIGURATION_ENABLED=false` 可整体关闭
4. **组件扫描**：`ContainerBuilder::componentScan()` 扫描命名空间下的
   `#[Component]`（含子类）注册为 Bean

### 配置系统

配置键统一在 `application.*` 命名空间下：

| 键 | 来源 | 说明 |
|----|------|------|
| `application.config_file` | `APP_CONFIG_FILE`，默认 `{basePath}/src/config.php` | 应用配置（数据库、缓存、日志等） |
| `application.container_config` | `APP_CONTAINER_CONFIG`，默认 `{basePath}/src/container.php` | 容器配置 |
| `application.logging.path` | `LOGGING_PATH`，默认 `{basePath}/logs` | 日志目录 |

`src/config.php` / `src/container.php` 是**应用项目侧**的文件，不在本仓库内。
容器配置支持两个键：

```php
return [
    'component_scan' => [
        'App\\attributes', // 扫描带 #[Component] 的类
    ],
    'configuration' => [
        AppConfiguration::class, // 加载 #[Configuration] 配置类
    ],
];
```

配置值支持 `ENV.XXX` 占位符占位，构建容器后统一替换为真实环境变量值。


### 核心模块

#### 依赖注入 (`di/src/`)
- 基于 PHP-DI 容器，`ContainerBuilder` 是唯一入口
- `#[Component]`：标记为组件类；`#[Configuration]`：配置类；
  `#[Bean]`：定义 Bean；`#[Service]`：组件（带可选别名与描述）
- 条件装配：`#[ConditionalOnClass]`、`#[ConditionalOnMissingClass]`、
  `#[ConditionalOnMissingBean]`、`#[ConditionalOnProperty]`
- `ComponentScanner` / `ComponentScannerBuilder`：组件扫描与扫描缓存
- 组件元数据组件（`MetadataComponentInterface`，如 `#[RpcClient]`）由对应模块
  生成代理，不创建对象定义

#### Web 框架 (`web/src/`)
- 基于 Slim 4
- `#[Controller]`：标记控制器类（`web/src/attribute/Controller.php`）
- 路由属性：`#[GetMapping]`、`#[PostMapping]`、`#[PutMapping]`、`#[PatchMapping]`、
  `#[DeleteMapping]`、`#[OptionsMapping]`、`#[RequestMapping]`
- 中间件属性：`#[CsrfToken]`、`#[PreAuthorize]`、`#[LoginOnly]`、`#[RateLimit]`、
  `#[ErrorHandler]`
- 控制器基类：`web/src/controller/AbstractController.php`
- 视图：`web/src/view/PhpView.php`（PHP 模板）、`TwigView.php`（Twig）

#### RPC 框架 (`rpc/src/`)
- 客户端：在接口上标 `#[RpcClient(service, version, ns, serialization, ...)]`
  （`rpc/src/attribute/RpcClient.php`），由 `RpcClientConfiguration` 生成代理
- 服务端：`#[RpcService]`（`rpc/src/attribute/RpcService.php`），
  `server/RpcServer.php` 为 final，用 `MiddlewareInterface` 组合定制
- 传输器（`rpc/src/transporter/`）：`GuzzleHttpTransporter`、`SocketTcpTransporter`、
  `SwooleTcpTransporter`、`SwooleCoroutineTcpTransporter`、`PooledTransporter`
- 中间件（`rpc/src/middleware/`）：`MiddlewareInterface`、`MiddlewareStack`、
  `DelegateRequestHandler`
- 服务发现（`rpc/src/servicediscovery/`）：`ServiceResolverInterface` 及其
  `Static` / `Dns` / `Cached` / `Chained` 实现，含 `loadbalance/` 负载均衡
- 编解码（`rpc/src/codec/`）：`HttpJsonRpcCodec`（JSON-RPC）、
  `TarsHttpJsonRpcCodec`（TARS，客户端用 `#[RpcClient(serialization: 'tars')]` 选用）

#### 弹性组件 (`resilience/src/`)
- 客户端中间件：`resilience/src/middleware/Retry.php`、`CircuitBreaker.php`
- 重试器：`retry/`（`RetryImpl`、`RetryConfig`、`RetryFactory`）
- 熔断器：`circuitbreaker/`（状态机 `ClosedState`/`OpenState`/`HalfOpenState`/
  `ForcedOpenState`/`DisabledState`，状态存储支持内存、Redis、Swoole Table）
- 指标与滑动窗口：`core/`（`Metrics`、`Clock`、`Counter`、`TryCall` 等）

#### 缓存系统 (`cache/src/`)
- PSR-16 实现：`ArrayCache`（内存）、`SimpleCache`、`SwooleTableCache`、
  `ChainedCache`（多级链）
- PSR-6 实现：`stash/CacheItemPool` + 驱动 `stash/driver/`
  （`Ephemeral`、`FileDriver`、`RedisDriver`、`Composite`）
- `RedisFactory`：Redis 客户端装配；`CacheConfiguration` 按 `application.cache`
  与 `CACHE_*` 环境变量决定启用哪些驱动

#### 数据库 (`db/src/`)
- `Connection` / `ConnectionInterface`（继承 PDO，v0.9 起 `connect()` 改名为
  `connectToDatabase()`，避免与 PHP 8.4 的静态 `PDO::connect()` 冲突）
- `QueryBuilder`、`Criteria`、`Statement`
- `AbstractCrudRepository` + `CrudRepositoryInterface`
- 连接池：`ConnectionPool`、`SingleConnectionPool`、`PooledTransactionManager`
- 实体属性（`db/src/attribute/`）：`#[Entity]`、`#[Column]`、`#[Id]`、`#[Table]`、
  `#[Repository]`、`#[ShardKey]`、`#[GeneratedValue]`、`#[NaturalId]`、
  `#[CreationTimestamp]`、`#[UpdateTimestamp]`、`#[Convert]`、`#[Embeddable]`、
  `#[Enumerated]`（已废弃）、`#[Transient]`

#### 事件系统 (`event/src/`)
- `EventDispatcher` / `LazyEventDispatcher` / `InMemoryEventDispatcher`
- 属性：`#[EventListener]`；`#[Async]` 所属的异步事件体系在 v0.9 已移除（仅占位）

#### 序列化 (`serializer/src/`)
- `Serializer`、`SerializerInterface`、`JsonSerializerInterface`
- `ClassMetadataFactory` / `ClassMetadata`：基于属性的字段元数据
- 归一化器：`normalizer/`（`DateTimeNormalizer`、`BinaryStringNormalizer`、
  `PhpEnumNormalizer` 等）
- 属性：`#[SerializeName]`、`#[SerializeIgnore]`

#### 反射系统 (`reflection/src/`)
- `ReflectionType`：类型解析（`parser/PhpstanTypeParser`、`parser/SimpleTypeParser`）
- `ReflectionDocBlockFactory`：解析 Phpstan / DocBlock 注解
- `analysis/`：静态类分析（`ClassMetadata`、`AttributeMetadata`）

#### 日志系统 (`logger/src/`)
- 基于 Monolog，`LoggerFactory` 产出 `LoggerInterface`
- 配置：`application.logging`（path、level 等），路径来自 `LOGGING_PATH`
- 处理器：`processor/CoroutineIdProcessor`（协程 ID）、
  `processor/JsonUnescapeUnicode`

#### Swoole 支持 (`swoole/src/`)
- 连接池：`pool/DefaultConnectionPool`、`SingleConnectionPool`、`PoolFactory`、
  `ConnectionProxyGenerator`（代理类生成）、`PoolConfig`
- 协程：`coroutine/Coroutine`、`Channel`
- 并发原语：`concurrency/`（`SwooleLock`、`SwooleCounter`，含无 Swoole 时的降级实现）

#### HTTP 客户端 (`http-client/src/`)
- `#[HttpClient(service, version, namespace, url, path, responseParser, ...)]`
  （`http-client/src/attribute/HttpClient.php`）标注接口生成代理
- `HttpProxyClientFactory` / `HttpClientFactory` / `HttpRpcExecutorFactory`
- 4xx/5xx 统一抛 `HttpClientException`，原始异常通过 `getPrevious()` 取

#### OpenTelemetry (`otel/src/`)
- `OtelConfiguration`、`Telemetry`（trace + metric）
- 中间件埋点：`middleware/TraceWebRequest`、`TraceRpcClient`、`TraceRpcServer`、
  `TraceGuzzleRequest`
- 数据库埋点：`event/TraceDbQuery`
- 请求结束刷新：`event/FlushTelemetryOnRequest`（监听
  `kuiper\runtime\event\RequestFinished`）
- Redis 埋点：`redis/TracingRedis`（由 `CacheConfiguration` 按配置装配）

#### 运行时 (`runtime/src/`)
- `Runtime`：Symfony Runtime 入口（见上文启动流程）
- `MappedRequestHandler`：把容器里的 `RequestHandlerInterface` 映射到请求
- Runner：`Psr15Runner`、`SwooleHttpRunner`、`FrankenPhpWorkerRunner`
- `AutoConfigurationLoader`：自动装配清单聚合
- 请求生命周期事件：`event/RequestStarted`、`event/RequestFinished`

#### 控制台 (`console/src/`)
- `ConsoleApplicationConfiguration`：注册 `#[AsCommand]`（Symfony Console 6.4 / 7.x 通用）
  命令，同时兼容 v0.8 的 `kuiper\di\attribute\Command`（`configure()`/`execute()` 写法）

#### 工具包 (`helper/src/`)
- `Config`：配置读写（`application.*` 命名空间）
- `ComposerJson`：读 `composer.json` 的 `extra.kuiper` 等元数据
- `functions.php`：`env()` 等全局函数（`autoload.files` 自动加载）


## 代码风格

### PHP 版本
- 使用 PHP 8.2+ 特性
- 所有文件必须包含 `declare(strict_types=1);`

### 编码标准
- 遵循 Symfony 编码标准
- 使用 PHP-CS-Fixer 进行格式化
- 配置文件：`.php-cs-fixer.dist.php`（finder 覆盖各包 `src/` 与根 `tests/`）
- 短数组语法：`[]` 而非 `array()`
- 严格类型声明：所有方法参数和返回值类型

### 属性使用
框架大量使用 PHP 8 Attribute（注解），而非 DocBlock 注解：
- 优先使用 `#[Attribute]` 语法
- 命名空间：`kuiper\di\attribute`, `kuiper\web\attribute`,
  `kuiper\http\client\attribute`, `kuiper\rpc\attribute`, `kuiper\db\attribute`,
  `kuiper\event\attribute`, `kuiper\serializer\attribute`

### 测试
- 测试文件命名：`*Test.php`，放在所属包的 `<包>/tests/`
- 测试目录：`tests/`（`autoload-dev` 中映射为 `kuiper\` → `tests/`）
- 基类：多数直接继承 `PHPUnit\Framework\TestCase`；需要框架公共能力时用根
  `tests/TestCase.php`（`kuiper\TestCase`）；Web 测试用
  `kuiper\web\test\WebTestCase`（`web/tests/test/WebTestCase.php`）

### Git hooks

`.githooks/` 随仓库分发，`just hooks`（等价 `git config core.hooksPath .githooks`）启用后，
`pre-commit` 会对**暂存的 PHP 文件**依次执行：

1. `bin/add-docreader.php` 补齐 `.docreader` 版权头（仅 `<包>/src/`）
2. `php-cs-fixer` 格式化（配置缺失或未安装时跳过）

跳过检查用 `git commit --no-verify`。全量补头部可手动跑
`php bin/add-docreader.php`（不传参数时扫描所有包 `src/`）。


## 组件扫描缓存配置

框架支持通过环境变量配置组件扫描缓存，提升启动性能：

### 环境变量

| 环境变量 | 默认值 | 说明 |
|---------|--------|------|
| `COMPONENT_SCAN_CACHE_ENABLED` | `"true"` | 是否启用组件扫描缓存 |
| `COMPONENT_SCAN_CACHE_TYPE` | `"ephemeral"` | 缓存类型：`ephemeral`（内存）或 `file`（文件） |
| `COMPONENT_SCAN_CACHE_DIR` | `sys_get_temp_dir()/kuiper-component-scan` | 文件缓存目录 |

实现在 `runtime/src/Runtime.php` 的 `configureComponentScanCache()`。

### 配置示例

```bash
# 开发环境：禁用缓存
export COMPONENT_SCAN_CACHE_ENABLED=false

# 生产环境：使用文件缓存
export COMPONENT_SCAN_CACHE_ENABLED=true
export COMPONENT_SCAN_CACHE_TYPE=file
export COMPONENT_SCAN_CACHE_DIR=/var/cache/kuiper/component-scan
```

### 程序化配置

如需手动配置缓存，可在 `di/src/ContainerBuilder.php` 上调用：

```php
$builder->setComponentScanCache($customCache);
```


## 环境变量

- `APP_ENV`: 应用环境（默认：dev）
- `APP_NAME`: 应用名称（默认：app）
- `APP_CONFIG_FILE`: 配置文件路径（默认：{basePath}/src/config.php）
- `APP_CONTAINER_CONFIG`: 容器配置文件路径（默认：{basePath}/src/container.php）
- `LOGGING_PATH`: 日志目录（默认：{basePath}/logs）
- `SERVER_MODE`: 运行时模式，`php`（默认）/ `swoole` / `frankenphp`
- `AUTO_CONFIGURATION_ENABLED`: 设为 `false` 关闭自动装配清单聚合
- `COMPONENT_SCAN_CACHE_*`: 组件扫描缓存，见上文
- `CACHE_*`、`DB_*`、`SWOOLE_*`、`WEB_*`、`VALINOR_*`：各包的配置项，
  完整清单见各包 `*Configuration.php` 中的 `env()` 调用


## 配置示例

### 创建配置类
```php
use kuiper\di\attribute\Configuration;
use kuiper\di\attribute\Bean;

#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function myService(): MyService
    {
        return new MyService();
    }
}
```

### 创建 Web 控制器
```php
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;

#[Controller]  // 已继承 Component，只需使用这一个
class UserController extends AbstractController
{
    #[GetMapping("/users")]
    public function list(): array
    {
        return ['users' => []];
    }
}
```

### 创建 RPC 客户端
```php
use kuiper\rpc\attribute\RpcClient;

#[RpcClient(service: 'OrderService', version: '1.0', ns: 'order')]
interface OrderClient
{
    public function find(int $id): array;
}
```

### 创建 HTTP 客户端
```php
use kuiper\http\client\attribute\HttpClient;

#[HttpClient(url: 'https://api.example.com')]
interface DemoClient
{
    public function get(string $path): array;
}
```


## 本地规则

全局规则位于 `~/.claude/CLAUDE.md`（含语言、提问、kubectl/helm、ACR 镜像域名等约定），
本仓库的专属约定以本文件为准。
