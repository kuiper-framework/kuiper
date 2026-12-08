# 运行时配置

## 概述

runtime 的配置有两层：**环境变量**（在 Symfony Runtime 的 dotenv 加载后读取，`.env` 文件里配置即可生效）与 **runtime 选项**（`$_SERVER['APP_RUNTIME_OPTIONS']` JSON）。本文按功能分组列出全部环境变量（对照 `runtime/src/Runtime.php`、`SwooleHttpRunner.php`、`AutoConfigurationLoader.php` 核实），并说明配置文件的合并优先级。

## 应用基础（APP_*）

| 环境变量 | 写入配置键 | 默认值 | 说明 |
|----------|-----------|--------|------|
| `APP_ENV` | `application.env` | `dev` | 应用环境名 |
| `APP_NAME` | `application.name` | `app` | 应用名（也被 [console](/modules/console/configuration) 用作 Symfony Console 应用名） |
| `APP_CONFIG_FILE` | `application.config_file` | `<project_dir>/src/config.php` | 业务配置文件路径；相对路径按 `project_dir` 解析（FrankenPHP worker 的工作目录不是项目根目录） |
| `APP_CONTAINER_CONFIG` | `application.container_config` | `<project_dir>/src/container.php` | 容器配置文件路径；composer.json `extra.kuiper.config-file` 优先于它 |
| `APP_DEBUG` | — | Symfony Runtime 决定 | 调试开关（Symfony Runtime 语义） |
| `APP_PROJECT_DIR` | — | Symfony Runtime 7.4+ 原生支持 | `project_dir` 以该变量名暴露成环境变量；旧版（6.4~7.3）由 kuiper 补齐同样行为 |

`project_dir` 是必需的 runtime 选项（`Runtime::getBasePath()`），缺失时抛 `RuntimeException` 并提示设置 `$_SERVER['APP_RUNTIME_OPTIONS']`。

其他 runtime 默认键：`application.base_path`（= `project_dir`）、`application.logging.path`（`LOGGING_PATH` 环境变量，默认 `<project_dir>/logs`，详见[日志配置](/modules/logger/configuration)）。

## `.env` 加载

`symfony/dotenv` 是 `kuiper/runtime` 的**硬依赖**，`Runtime` 构造时默认读取
`<project_dir>/.env`（父类 `SymfonyRuntime` 的行为），`composer install --no-dev`
的生产镜像同样生效。要点：

- **默认加载**：`.env` 里定义的键写入 `$_ENV` / `$_SERVER`，随后由
  `kuiper\helper\env()` 读取；`APP_ENV` / `APP_DEBUG` 也可由 `.env` 提供。
- **关闭 / 调整**（runtime 选项，透传给 `SymfonyRuntime`）：

| 选项 | 默认 | 说明 |
|---|---|---|
| `disable_dotenv` | `false` | `true` 时**跳过** `.env`（测试或配置全部来自命令行/环境时用） |
| `dotenv_path` | `.env` | 换 `.env` 文件名（相对 `project_dir`） |
| `dotenv_extra_paths` | 无 | 追加加载的文件列表（相对 `project_dir`） |
| `dotenv_overload` | `false` | `true` 时用 `.env` **覆盖**已存在的环境变量（默认相反：已存在的变量优先） |
| `use_putenv` | `false` | `true` 时写回 `putenv()`（不推荐，有全局副作用） |

- **未用 Runtime 引导的应用**（如 `kuiper\swoole\Application` 直连、自行
  `require vendor/autoload.php` 后手工建容器）不经过 `SymfonyRuntime::__construct`，
  框架不会替它们加载 `.env`——这类应用需自行声明 `symfony/dotenv` 并调用加载逻辑。

::: warning 为什么以前会「静默失效」
`SymfonyRuntime` 只在 `class_exists(Dotenv::class)` 为真时才加载 `.env`；未安装时
用内部 `MissingDotenv` 占位类**静默跳过**，不抛异常也不给提示。dotenv 曾经只在
根包 `require-dev` 里，`--no-dev` 生产镜像装不到它。0.9.4 起由 `kuiper/runtime`
硬依赖兜住，此问题不再出现；历史原因见 [M19 dotenv](/guide/migration-v0.9.4#m19-dotenv)。
:::

## 运行模式

| 环境变量 | 默认值 | 说明 |
|----------|--------|------|
| `SERVER_MODE` | 空（等价 `php`） | `php` / `swoole` / `frankenphp`（大小写不敏感）；非法值启动即抛异常 |
| `FRANKENPHP_WORKER` | 未设置 | `1` 时自动识别 FrankenPHP worker 模式（无需设置 SERVER_MODE） |
| `FRANKENPHP_LOOP_MAX` | `500` | FrankenPHP worker 处理的最大请求数（超过后 worker 退出，由 FrankenPHP 重启）；非数值回落 500 |

`SERVER_MODE=frankenphp` 或 `FRANKENPHP_WORKER=1` 在 `frankenphp_handle_request()` 不可用时（非 worker 环境）抛 `RuntimeException`，错误信息前缀区分触发方式。

## Swoole 服务器（SWOOLE_*）

仅 `SERVER_MODE=swoole` 时生效（`SwooleHttpRunner`）：

| 环境变量 | 默认值 | 说明 |
|----------|--------|------|
| `SWOOLE_HOST` | `0.0.0.0` | 监听地址 |
| `SWOOLE_PORT` | `8080` | 监听端口 |
| `SWOOLE_ENABLE_COROUTINE` | `true` | 请求回调是否运行在协程中（布尔语义：`1/true/on/yes` 为开，`0/false/off/no` 为关，非法值启动即抛异常）。默认开启，与 v0.8 及 Swoole 自身默认一致——协程客户端（`Swoole\Coroutine\*`）在非协程 worker 中执行 IO 会永久挂起（请求超时且无错误日志）；显式关闭后启动日志会输出告警提示 |
| `SWOOLE_WORKER_NUM` | `4` | worker 进程数 |
| `SWOOLE_TASK_WORKER_NUM` | `0` | task worker 进程数（需安装 `kuiper/task` 组件；0 表示不启用 task 体系，行为与未装组件一致）。见 [Task 组件文档](/modules/task/) |
| `SWOOLE_MAX_REQUEST` | `0` | worker 处理的最大请求数（0 表示不限制） |
| `SWOOLE_PACKAGE_MAX_LENGTH` | 未设置（Swoole 默认 2MB） | 单个请求报文上限（字节）。大请求体服务（如图片上传）必须显式设置，超限连接会被 Swoole 直接断开。v0.8 默认 10MB（`10485760`），升级后沿用旧上限需显式设置，见[迁移说明](/guide/migration-v0.9#swoole-运行环境变量) |
| `SWOOLE_LOG_LEVEL` | `4` | Swoole 日志级别 |
| `SWOOLE_ALLOW_FORK_FALLBACK` | `false` | 排障逃生舱：容器在 worker 内重建失败时允许回退 fork 副本的 handler（可能复用主进程 DB/Redis 连接，不推荐生产开启） |

## 组件扫描缓存（COMPONENT_SCAN_CACHE_*）

组件扫描（`ComponentScanner`）的结果可缓存，避免每次请求重复扫描：

| 环境变量 | 默认值 | 说明 |
|----------|--------|------|
| `COMPONENT_SCAN_CACHE_ENABLED` | `true` | 布尔语义（大小写不敏感，非法值抛异常）；`false` 时显式关闭缓存 |
| `COMPONENT_SCAN_CACHE_TYPE` | `ephemeral` | `ephemeral`（进程内存）或 `file`；**未知值抛异常**（不再静默回落内存缓存） |
| `COMPONENT_SCAN_CACHE_DIR` | `sys_get_temp_dir()/kuiper-component-scan` | 文件缓存目录（`file` 类型，TTL 3600 秒） |

长驻进程（Swoole / FrankenPHP worker）用默认的 `ephemeral` 即可——worker 重建容器时进程内存缓存仍在；php-fpm 这类每请求重建容器的场景想跨请求复用扫描结果时用 `file`。

## 自动装配清单（AutoConfigurationLoader）

框架模块的配置类默认**自动注册**：`AutoConfigurationLoader` 聚合根 composer.json 与 `vendor/composer/installed.json` 里各包的 `extra.kuiper` 声明，业务应用无需在 `container.php` 手工列出 `LoggerConfiguration`、`CacheConfiguration` 等。

**声明方式**（库包或应用自身的 composer.json）：

```json
{
    "extra": {
        "kuiper": {
            "configuration": ["Acme\\GreetingConfiguration"],
            "component-scan": ["Acme\\"]
        }
    }
}
```

聚合规则：

1. **排序**: `kuiper\` 前缀的配置类排最前（框架默认装配优先，按 vendor 包名字典序收集，包内保持声明顺序）；其余配置类（vendor 包与**应用根包**的声明混在同一列表）整体按**类名字典序**排序——根包的声明并不保证排在最后。需要覆盖框架默认装配时，在 `container.php` 显式列出配置类（显式注册的类从自动清单剔除，且注册顺序在自动清单之后，见下一条）
2. **去重**: 同一配置类只加载一次（vendor 与根包重复声明时保留第一次）；应用 `container.php` 显式列出的类从自动清单中剔除，注册顺序在自动清单之后
3. **条件装配**: 配置类是否真正生效仍由 `#[ConditionalOnClass]` 等运行时条件决定——可选依赖未安装时对应配置类整体跳过，不报错
4. **缓存**: 聚合结果缓存到 `<project_dir>/cache/kuiper-auto-configuration.json`（纯 JSON，读取不执行代码）；`composer.json` / `installed.json` 的修改时间变化时自动失效。项目目录不可写时（如只读镜像部署）自动回退到 `sys_get_temp_dir()/kuiper-autoconfig-{uid}/kuiper-auto-configuration.json.{md5(project_dir)}`：回退目录按 uid 隔离、权限 0700，**文件名带项目目录哈希逐项目隔离**（同一 uid 下可能跑多个应用，缓存失效判断只比各自的 composer.json 修改时间，不带哈希会让第二个应用读到第一个应用的配置类清单与组件扫描命名空间），缓存内容里同样带项目哈希做二次校验。目录权限 0700 只在**新建**时设置——已存在的目录可能是有意共享的（0755/0775），收紧会让 fpm / cli 双用户部署立即不可访问
5. **开关**: `AUTO_CONFIGURATION_ENABLED=false` 整体关闭自动装配（布尔值经 `FILTER_VALIDATE_BOOLEAN` 解析，`.env` 里配置同样生效）

注意 composer.json 里声明扫描命名空间的键是**连字符** `component-scan`。

## 配置合并优先级

配置的叠加顺序（后加载的覆盖/补充先加载的）：

```text
1. runtime 默认键        application.env / name / config_file / container_config
                         / base_path / logging.path
2. ENV 快照              顶层 ENV 命名空间 = $_ENV + $_SERVER
3. 业务配置              application.config_file（默认 src/config.php），merge() 合并
                         （列表值追加而非覆盖；null 值删除对应条目）
4. 容器配置              src/container.php —— configuration（显式注册，排最后）
                         与 component_scan（与自动聚合的合并）
```

容器构建完成后统一展开占位符（`{XXX}` 引用其他配置项、`{ENV.XXX}` 引用环境变量），`ENV.*` 前缀的键自身不做展开——环境变量值里恰好含 `{...}` 不会被误解析。占位符语义详见[helper 配置指南](/modules/helper/configuration)。

## 相关页面

- [概述](index) - 入口与 runner 选择
- [应用生命周期](lifecycle) - 请求事件与 runner 行为
- [helper 配置指南](/modules/helper/configuration) - Config 键语法与占位符
