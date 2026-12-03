# RPC 请求不进 access.log —— 缺口评估与修复报告

- 基线：v0.9（`e544da03`）
- 分支：`wenbinye/feat-rpc-access-log`
- 来源：0.9.4-RC4 下游冒烟报告观察项 1（`~/smoke-report-v094-rc4.md`）

## 1. 现象

web + RPC 共存应用（swoole 模式）里，`POST /rpc` 的请求**不写入 access.log**，
运维侧在 access.log 里看不到任何 RPC 流量；同一次请求的 `GET /` 正常记录。

RC4 冒烟报告原文：

> **RPC 请求不进 access.log**：web 的 AccessLog 中间件不覆盖 /rpc 分支
> （POST /rpc 无访问日志行）。RPC 走 JsonRpcHttpRequestHandler 独立链路，
> 属既有设计，但运维视角 RPC 调用缺少访问日志，值得确认是否有意。

## 2. 定位结论

### 2.1 access log 中间件挂在哪

`kuiper\web\middleware\AccessLog` 是 **Slim 的中间件**，经
`WebConfiguration::addMiddleware()` 注入 `application.web.middleware`，再由
`WebConfiguration::requestHandler()` 挂到 Slim App 上：

```php
// web/src/WebConfiguration.php
$resolved = is_string($middleware) ? $container->get($middleware) : $middleware;
if ($resolved instanceof MiddlewareInterface || is_callable($resolved)) {
    $app->add($resolved);      // ← 挂进 Slim App 的中间件栈
}
```

因此它**只覆盖经过 Slim App 的请求**。

### 2.2 为什么 /rpc 不经过它——不是路径判断问题，是另一条处理链

`POST /rpc` 的完整链路（web + RPC 共存，入口 `MappedRequestHandler`）：

```
MappedRequestHandler (runtime 包)
  ├─ 路径前缀命中 /rpc → JsonRpcHttpApplication (rpc 包)
  │                     → JsonRpcHttpRequestHandler
  │                     → RpcServer → RpcServerRpcRequestHandler（RPC 中间件链）
  └─ 其余路径 → web handler（Slim App）→ web 中间件链（含 AccessLog）
```

RPC 分支由 `MappedRequestHandler::byPathPrefix($rpcPath)` 直接分发，
**整条链上没有任何 Slim App**，web 的 AccessLog 自然不会被执行。

结论：**RPC 请求走的是独立的 PSR-15 处理链，与 web 的 Slim 中间件栈不相交**。
不是「路径前缀判断写错了」，也不是「swoole 模式特有」——`php` / `frankenphp`
模式同样记录不到（入口分发发生在任何 runner 之前）。

### 2.3 rpc 包已有的访问日志能力

`kuiper\rpc\server\middleware\AccessLog`（RPC 语义层）存在，记录服务名、
方法名、耗时与成功标志。但它有两个限制：

1. **默认不启用**——需在 `application.rpc.server.middlewares` 里显式配置；
2. **写入 root logger**（不是 web 的 access.log 文件），格式是 PSR-3
   context（`service` / `method` / `duration_ms` / `success`），与 web 的
   CLF 文本行不同，且无法按 HTTP 维度（路径、状态码、来源 IP）聚合。

所以现状是：**RPC 流量在 HTTP 访问日志里完全不可见**，除非用户自己额外配置
RPC 中间件并接受两套日志格式。

## 3. 语义评估：RPC 请求该不该计入 access log

结论：**应当记录，且可安全实现**。理由与取舍如下。

### 3.1 应当计入

- **access.log 的语义是 HTTP 传输层日志**。`POST /rpc` 就是一次 HTTP 请求，
  有路径、状态码、耗时、来源 IP——全部字段天然可用。运维排查「服务整体流量
  与耗时」时，缺了 RPC 分流就得到偏斜的结论（web 流量被当成全部流量）。
- **框架能可靠区分**。分流点是确定的（`MappedRequestHandler` 的前缀匹配），
  不需要猜测「这个请求算不算 RPC」。
- **格式无需新增**。CLF 格式的请求行本来就带路径（`POST .../rpc`），
  web 请求与 RPC 请求天然可分；协议（`HTTP/1.1`）、状态码、耗时（`rt=`）
  共用同一套字段，不引入第二种格式、不破坏既有日志解析。
- **与既有 RPC 中间件互补而非重复**：web access.log 记 HTTP 传输层
  （谁、从哪、多久），RPC 中间件记调用层（哪个服务、哪个方法、成没成）。

### 3.2 必须在文档里讲清的语义边界

| 事项 | 结论 |
|---|---|
| **RPC 成败不在 HTTP 层** | JSON-RPC 业务错误在 HTTP 层仍返回 **200**（协议规定：错误在响应体的 `error` 字段里）。access.log 里的 `200` **不代表 RPC 成功**，需要区分成败必须启用 `kuiper\rpc\server\middleware\AccessLog` |
| **RPC 端点自身的 404/405** | 方法不对、路径不在 `application.rpc.server.paths` 内 → RPC 应用直接拒绝，未进入 JSON-RPC 处理，**不记录** |
| **健康检查** | 纯 RPC 部署（入口是 `JsonRpcHttpApplication`）下 `/`、`/status.html`、`/health` 由应用直接返回，**不记录**（避免探针刷屏）；web + RPC 共存时这些路径按前缀规则落 web 层，由 web 自己的 access log 记录 |
| **请求体** | `log_post_body` 开启时 RPC 报文原文也会被记录（含业务参数），需注意敏感信息 |

### 3.3 默认开关的取舍

新增 `application.web.access_log_include_rpc`（环境变量 `WEB_ACCESS_LOG_INCLUDE_RPC`）：

| 默认值 | 理由 | 代价 |
|---|---|---|
| **`true`（采用）** | 与 `access_log_enabled`（默认 `true`）语义一致：「HTTP 访问日志默认开启」；运维开箱即可看到 RPC 流量——这正是本次缺口的诉求；0.9 尚未正式发布，行为变更窗口合适 | 存量应用升级后 access.log 体积增加（RPC 流量通常远大于 web 流量）；可用开关或 `log_sample_rate` 缓解 |
| `false` | 零行为变更，存量应用不受影响 | 缺口仍然存在，运维必须显式配置才可见；与 `access_log_enabled` 默认开启的哲学不一致 |

取 `true`，并在 CHANGELOG 与文档中写明关闭方式。

## 4. 改法

### 4.1 新增 PSR-15 适配器（runtime 包）

`runtime/src/MiddlewareRequestHandler.php`：把 PSR-15 中间件适配成请求处理器
（Slim 的中间件栈之外无法直接复用 `MiddlewareInterface`）：

```php
final class MiddlewareRequestHandler implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->middleware->process($request, $this->handler);
    }
}
```

### 4.2 rpc 侧装配（`RpcServerConfiguration::createHttpApplication()`）

复用 **web 的 AccessLog bean**（同一个 logger、同一个 formatter、同一个
采样率、同一个文件）包装 JSON-RPC 请求处理器：

```php
private function wrapWithAccessLog(ContainerInterface $container, RequestHandlerInterface $handler): RequestHandlerInterface
{
    if (!$this->config->getBool('application.web.access_log_enabled', true)
        || !$this->config->getBool('application.web.access_log_include_rpc', true)) {
        return $handler;
    }
    if (!$container->has(WebAccessLog::class)) {
        return $handler;   // web 未装配（纯 RPC 部署）：静默跳过
    }
    $accessLog = $container->get(WebAccessLog::class);
    if (!$accessLog instanceof WebAccessLog) {
        return $handler;
    }

    return new MiddlewareRequestHandler($accessLog, $handler);
}
```

要点：

- **包装在内层 `JsonRpcHttpRequestHandler` 上**，而不是外层
  `JsonRpcHttpApplication`——后者的健康检查路径会被一并记录（探针刷屏），
  端点自身的 404/405 也会被记录。包在内层则只记录真正进入 JSON-RPC 处理的请求。
- **web 未装配时静默跳过**：rpc 包虽硬依赖 `kuiper/web`，但用户可以不加载
  `WebConfiguration`（此时容器里没有 AccessLog bean）。
- **总开关联动**：`access_log_enabled=false` 时 RPC 也不记录——「关闭访问日志」
  应当对全部流量生效。

### 4.3 web 侧配置（`WebConfiguration`）

```php
'access_log_enabled' => env_bool('WEB_ACCESS_LOG_ENABLED', true),
'access_log_include_rpc' => env_bool('WEB_ACCESS_LOG_INCLUDE_RPC', true),
```

## 5. 效果验证

真实容器装配（`LoggerConfiguration` + `HttpMessageFactoryConfiguration` +
`WebConfiguration` + `RpcServerConfiguration`），入口 `MappedRequestHandler`：

```
$ curl -X POST http://127.0.0.1:9801/rpc -d '{"jsonrpc":"2.0","id":1,...}'
200 {"jsonrpc":"2.0","error":{"code":-32601,"message":"Service not found: demo.Demo"},"id":1}

access.log:
- - - [...] "GET 127.0.0.1:9801/web-path HTTP/1.1" 404 665 "" "" "-" rt=3.14 {"query":""} {"pid":1666751}
- - - [...] "POST 127.0.0.1:9801/rpc HTTP/1.1" 200 89 "" "" "-" rt=0.49 {"query":""} {"pid":1666751}
```

web 请求与 RPC 请求**同一个文件、同一种格式**，路径（`/rpc`）天然区分。

开关行为实测：

| 场景 | web 请求 | RPC 请求 |
|---|---|---|
| 默认 | ✅ 记录 | ✅ 记录 |
| `access_log_include_rpc=false` | ✅ 记录 | ❌ 不记录 |
| `access_log_enabled=false` | ❌ 不记录（无日志文件） | ❌ 不记录 |
| RPC 端点自身 404（方法/路径不对） | — | ❌ 不记录（未进入 JSON-RPC 处理） |

纯 RPC 部署（入口是 `JsonRpcHttpApplication`）同样生效：`POST /rpc` 记录，
`GET /health` 不记录。

## 6. 测试

新增 `rpc/tests/server/RpcServerAccessLogTest.php`（4 个用例，真实容器 +
真实日志文件断言）：

- `testRpcRequestIsWrittenToAccessLog`——RPC 请求写入 access.log，web 请求仍记录；
- `testRpcRequestIsNotLoggedWhenSwitchIsOff`——开关关闭时只记 web；
- `testRpcRequestIsNotLoggedWhenAccessLogIsDisabled`——总开关关闭时不产生日志文件；
- `testRpcEndpointRejectionsAreNotLogged`——RPC 端点自身 404 不记录（语义边界回归）。

新增 `runtime/tests/MiddlewareRequestHandlerTest.php`（2 个用例）：适配器委托与
异常传播。

全量验证：`just verify`（lint / cs / composer-check / test）通过，
**4076 tests / 11456 assertions**（基线 4070 tests，净增 6 个用例）。

## 7. 文档

- `docs/modules/web/middleware.md`：新增「AccessLog 访问日志中间件」章节
  （配置表、RPC 计入说明、语义边界、formatter 覆盖）；
- `docs/modules/web/index.md`：两处配置示例补充 `access_log_include_rpc`；
- `docs/modules/rpc/server.md`：新增「RPC 请求的访问日志」小节；
- `CHANGELOG.md`：Unreleased 段记录 Added（配置项）与 Fixed（缺口修复）。

## 8. 遗留与建议

- **RPC 成败仍需 RPC 层中间件**：本修复解决的是「HTTP 维度看不到 RPC 流量」，
  不解决「RPC 业务成败不可见」。后者由 `kuiper\rpc\server\middleware\AccessLog`
  承担（默认不启用，需显式配置）——是否应当默认启用属于另一项语义决策
  （会改变所有 RPC 应用的日志量与格式），本次未纳入范围。
- **RPC 流量大的服务**：建议下调 `application.web.log_sample_rate` 或关闭
  `application.web.access_log_include_rpc`，避免 access.log 膨胀。
