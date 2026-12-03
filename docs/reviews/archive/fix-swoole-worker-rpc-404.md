# swoole 模式 POST /rpc 全 404 —— 缺陷分析与修复报告

- 基线：v0.9（`bd6cc63a`）
- 分支：`fix/swoole-worker-rpc-404`
- 来源：下游 ip-server 升级实测（条目 136，RC3 已发布缺陷）

## 1. 缺陷现象

`swoole` 模式下，所有 `POST /rpc` 请求返回 404；`frankenphp` / `php` 模式不受影响。

真实 Swoole server 端到端实测（web + RPC 共存应用，入口返回 `MappedRequestHandler`）：

| 模式 | 基线（未修复） | 修复后 |
|---|---|---|
| `SERVER_MODE=swoole` | `POST /rpc` → **404**（Slim 的 404 页面） | `POST /rpc` → **200**（JSON-RPC 响应） |
| `SERVER_MODE=php`（php -S） | `POST /rpc` → 200 | `POST /rpc` → 200 |
| `GET /health`（两种模式） | 404（web 层，见评估项 ①） | 404（web 层，行为不变） |

## 2. 根因

入口 `public/index.php` 返回的是 `$container->get(MappedRequestHandler::class)`
（`docs/guide/migration-v0.9.md` 约定的统一入口）。`MappedRequestHandler` 按
`application.http.rpc_path`（默认 `/rpc`）前缀把请求分发给
`JsonRpcHttpApplication`，其余请求落到 web handler 兜底。

`php` / `frankenphp` 模式直接使用入口实例（`Psr15Runner` /
`FrankenPhpWorkerRunner`），因此请求始终经过 `MappedRequestHandler`。

`swoole` 模式在 `onWorkerStart` 重建 handler（fork 后不能复用主进程的连接），
重建逻辑在 `Runtime::createApplicationFactory()`：

```php
// 修复前
$handlerClass = $container->has(RequestHandlerInterface::class)
    ? RequestHandlerInterface::class   // ← 命中 web handler
    : $applicationClass;               // ← 本该走这里（MappedRequestHandler）
```

`WebConfiguration::requestHandler()` 的 `#[Bean]` 返回类型是
`RequestHandlerInterface`，按 bean 命名规则**占用 `RequestHandlerInterface::class`
这个 bean 名**；而 `RpcServerConfiguration` 注册的入口分发器占用
`MappedRequestHandler::class`。web + RPC 共存时两个 bean 同时存在，重建逻辑优先
取前者 → 请求被直接交给 web handler（Slim App，没有 `/rpc` 路由）→ **全部 404**。

容器布局实测（真实 `WebConfiguration` + `RpcServerConfiguration` 装配）：

```
Psr\Http\Server\RequestHandlerInterface    has=true   → Slim\App
kuiper\runtime\MappedRequestHandler        has=true   → MappedRequestHandler
```

原注释里"优先取 `RequestHandlerInterface`……按 `applicationClass(Slim\App)`
直接取会跳过路由注册导致 404"的理由对**纯 web 应用**成立（web 路由注册发生在
`requestHandler` bean 构造时），但在装了 rpc 包的应用里优先级反了。

## 3. 修复

`runtime/src/Runtime.php`：worker 重建时优先取框架组装的统一入口
`MappedRequestHandler`，其余情况保持原顺序。

```php
if ($container->has(MappedRequestHandler::class)) {
    $handlerClass = MappedRequestHandler::class;   // 入口分发器（/rpc 前缀 + web 兜底）
} elseif ($container->has(RequestHandlerInterface::class)) {
    $handlerClass = RequestHandlerInterface::class; // 纯 web 应用
} else {
    $handlerClass = $applicationClass;              // 无配置类的应用
}
```

行为矩阵：

| 应用形态 | 容器内容 | worker 重建取到 | 结果 |
|---|---|---|---|
| web + RPC（下游现状） | Mapped + `RequestHandlerInterface`(web) | `MappedRequestHandler` | `POST /rpc` 200、web 路由正常 |
| 纯 web | 只有 `RequestHandlerInterface` | `RequestHandlerInterface`（不变） | 不回归 |
| 纯 RPC | Mapped | `MappedRequestHandler` | `POST /rpc` 200 |
| 无 handler bean | — | 入口类名 / fork 副本（不变） | 不回归 |

`php` / `frankenphp` 模式不走重建路径，完全未受影响。

## 4. 回归测试

- `runtime/tests/RuntimeSwooleWorkerRebuildTest.php`：用 fixture 模拟 web + RPC
  共存的 bean 布局（`RequestHandlerInterface` 名字被 web bean 占用 +
  `MappedRequestHandler` 入口 bean），断言 worker 重建后 `POST /rpc` 命中 RPC
  分支、非 RPC 路径仍落 web handler；另有一条纯 web 容器守卫用例。
- `tests/integration/runtime/SwooleRpcEntrypointTest.php`：真实
  `WebConfiguration` + `RpcServerConfiguration` 装配 + 真实 `Runtime` 的 worker
  重建，断言重建结果仍是 `MappedRequestHandler` 且 `POST /rpc` 返回 JSON-RPC 响应。
- 两条用例均在基线代码上验证为**红**（fixture 版：404；集成版：重建结果为
  `Slim\App`），修复后转绿。
- 端到端：真实 Swoole server（ext-swoole 6.2.3）+ curl 复现与验证，
  基线 404 → 修复后 200。

全量：`just verify` 通过（phpstan level 9 无错误、php-cs-fixer 无差异、
composer-json-fixer 一致），**4070 tests / 11437 assertions 通过**
（基线 4062 + 新增 8），cache 包 329 tests 全绿。

## 5. 评估项 ①：health 路径（`JsonRpcHttpApplication` 的 `HEALTH_PATHS`）

**结论：不改代码，写文档说明归属。**

实测（web + RPC 共存、入口 `MappedRequestHandler`）：`GET /health`、
`GET /status.html`、`GET /` → 404（web 层）；`POST /rpc` → 200。
即 `JsonRpcHttpApplication` 承诺的健康路径在其**作为入口 handler**（纯 RPC
服务）时成立，经 `MappedRequestHandler` 入口时不成立。

不在框架层把健康路径抢给 RPC 分支的理由：

1. 框架无法区分"web 应用想自己处理 health"与"web 没处理 health"——Slim 没有
   可查询"某路径是否已注册路由"的公开 API。任何默认抢占都会覆盖用户自定义的
   健康检查路由与响应内容（`HealthyStatus` 的 path/body 可自定义），甚至让
   故意返回 503 的就绪探针被 `200 ok` 掩盖。
2. `JsonRpcHttpApplication` 的 `HEALTH_PATHS` 是**该 handler 自身**的行为契约
   （文档 §4 已给出"入口直接用它"的用法），不是 `MappedRequestHandler` 的路由承诺。

下游可选方案（均已写入 `docs/modules/rpc/server.md` 新增小节
「web + RPC 共存时的路由与健康检查」）：

- 纯 RPC 服务：入口直接返回 `JsonRpcHttpApplication` → 健康路径全部可达；
- 纯 RPC 服务（保持 `MappedRequestHandler` 入口）：`application.http.rpc_path`
  配成 `/`，所有请求进 RPC 分支（web 路由同时失效，适合确实没有页面的服务）；
- web + RPC 共存：用 web 层能力（`WEB_HEALTH_CHECK_ENABLED=true`，
  默认 `/status.html`；路径可经 `application.web.middleware` 自定义）。

## 6. 评估项 ②：cache 的 `mergeWhenAbsent` 与 Redis 挂载语义

**结论：已修（向后兼容）。**

复现（对照实验）：

| 用户配置 | `CACHE_REDIS_ENABLED` | 修复前 | 修复后 |
|---|---|---|---|
| 无 redis 节点 | 未设 / false | 不挂载 ✓ | 不挂载 ✓ |
| 无 redis 节点 | true | 挂载 ✓ | 挂载 ✓ |
| 显式节点（如白名单） | 未设 | 挂载 ✓ | 挂载 ✓ |
| 显式节点（如白名单） | **false** | **挂载 ✗（关不掉）** | **不挂载 ✓** |
| 显式 `enabled=false` | true | 无法表达 ✗ | 不挂载 ✓ |
| 显式 `null` | true | 挂载（null 在 isset 语义下等同未配置） | 同左（改用 `enabled=false` 表达关闭） |

根因：`mergeWhenAbsent` 只在节点缺失时写默认值，用户一旦显式配置了
`application.cache.redis`，环境变量开关被整体跳过；同时 `isset` 语义把显式
`null` 当作"未配置"，`null` 表达的关闭意图也被默认值覆盖。同一现象在
memory/file 驱动上不存在——它们的挂载判定是子键 `enabled`，`mergeWhenAbsent`
按子键递归合并。

修复（`cache/src/CacheConfiguration.php`）：引入
`application.cache.redis.enabled` 子键，与 memory/file 驱动模式对齐，按固定
优先级归一化挂载语义：

1. 用户显式写的 `enabled` 子键
2. `CACHE_REDIS_ENABLED` 显式设置的值
3. 节点存在性（环境变量未设置时保持旧行为：显式配置节点即挂载）

行为变化仅"显式节点 + `CACHE_REDIS_ENABLED=false`"这一组合（挂载 → 关闭，
正是缺陷场景），其余组合与旧行为完全一致。实现要点：

- 用户原始节点必须在 `mergeWhenAbsent` **之前**捕获（合并后框架默认值与用户
  配置无法区分）；`getDefinitions()` 重复调用幂等；
- 挂载判定从 `isset($options['redis'])` 改为 `redis.enabled` 子键；
- 简写 `CACHE_IMPLEMENTATION=redis` 改为确保 `enabled=true`（白名单等子键原样
  保留；用户显式 `enabled=false` 时简写不推翻）；
- 文档同步：`docs/modules/cache/best-practices.md`、
  `docs/modules/cache/configuration.md`、`docs/concepts/configuration.md`。

## 7. 提交

| commit | 内容 |
|---|---|
| `b593263c` | 🐛 fix(runtime): swoole worker 重建优先取入口 MappedRequestHandler，修复 POST /rpc 全 404 |
| `f35309a1` | 🐛 fix(cache): CACHE_REDIS_ENABLED=false 能关掉显式配置的 redis 节点——挂载语义归一化 |
| `51e18189` | 📝 docs(rpc): 说明 web+RPC 共存时健康检查路径的归属 |

（未 push，分支留在本地。）
