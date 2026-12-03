# kuiper 全面安全审计报告（2026-12-04）

- **基线**：本地 v0.9 HEAD（`bab25246`），分支 `security/audit-and-pinning`
- **范围**：web 会话、rpc 认证边界与日志、db SQL 拼接面、代理生成 eval 面、错误信息泄露面、依赖面；只读审计，未修改任何产品代码（rpc 文档补充与 workflow 改造为配置/文档改动，各自单独提交）
- **方法**：逐项阅读源码 + grep 交叉验证；依赖审计用 `composer audit --locked`（lock 与主 worktree 同提交）

## 结论速览

| 级别 | 编号 | 发现 | 状态 |
|---|---|---|---|
| 高危 | — | 无 | — |
| 中危 | M-1 | RPC 错误响应透传服务端异常 message 原文（可能含 SQL 片段/内网地址/路径） | 待修，建议另立条目 |
| 中危 | M-2 | `/rpc` 挂载即暴露全部方法：默认无认证 + 默认任意 POST 路径可达 | 已文档化（本次）；默认值收敛另行评估 |
| 低危 | L-1 | `Statement::orderBy` 方向不白名单，与 `Criteria`→`Sort` 校验不一致 | 待修（建议对齐） |
| 低危 | L-2 | `PhpSession` 的 cookie 安全属性完全依赖 php.ini，无强制与告警 | 待修（建议告警） |
| 低危 | L-3 | `WEB_ERROR_INCLUDE_STACKTRACE` 默认 `on_trace_param`（生产已被强制 `never` 兜底） | 默认值可再收紧 |
| 低危 | L-4 | `Sort`/`Criteria` 排序列名无字符集校验（信任调用方） | 文档提示即可 |
| 信息 | I-1~I-7 | 会话默认值 ✓、eval 输入面 ✓、OIDC 现状、掩码覆盖限制、依赖无公告 ✓、ipx §6 复核、RawClause ✓ | 详见正文 |

---

## 中危

### M-1 RPC 错误响应透传服务端异常 message 原文

- **证据**：
  - `rpc/src/codec/AbstractJsonRpcCodec.php:107`——error payload 的 `message` 直接取 `$error->getMessage()`；`file`/`line` 已排除 ✓，但 **message 本身原文下发**；
  - `rpc/src/server/RpcServerRpcRequestHandler.php:144-145`——业务方法抛出的任意 `\Throwable` 以 `INTERNAL_ERROR` + `$e->getMessage()` 返回（服务端日志同时留全量，`RpcServerRpcRequestHandler.php:85-87`）。
- **风险**：PDO 异常 message 常带 SQL 片段与表名；网络/连接异常可能带内网 endpoint（如 `tcp://10.x.x.x:8000`）；文件异常带服务器路径。`/rpc` 若暴露在半可信网络，攻击者可借错误消息绘制内部拓扑与 schema。
- **修复建议（概要，另行立条目实现）**：`INTERNAL_ERROR` 分支不下发原始 message，改用固定文案（如 `"Internal error"` + 短 error id 供关联服务端日志）；`JsonRpcServerException`/`AuthenticationException`/`RateLimitExceededException` 等框架可控异常维持透传（它们的消息是框架自己写的）。

### M-2 `/rpc` 挂载即暴露全部方法：默认无认证 + 默认任意 POST 路径可达

- **证据**：
  - 服务端默认中间件链只有自动前置的 `AccessLog` + 配置项 `application.rpc.server.middlewares`（默认空）——`rpc/src/RpcServerConfiguration.php:228-249`；`AuthenticationMiddleware` 在源码中无任何默认装配点（grep 仅命中类定义与异常 docblock）；
  - `rpc/src/server/JsonRpcHttpApplication.php:40,63`——`rpcPaths` 为 null（默认）时**任意 POST 路径**都交给 JSON-RPC handler（兼容旧客户端）；
  - 挂载前缀默认 `/rpc`（`RPC_SERVER_PATH` env / `application.http.rpc_path`，`rpc/src/RpcServerConfiguration.php:86,302`）。
- **风险**：部署者若误以为「框架有默认认证」或「网关只拦 `/rpc` 就够了」，会出现：① `/rpc` 直连即调全部方法；② 网关按路径前缀做的访问控制被绕过（对 `/anything` 的 POST 同样执行 RPC）。
- **处置**：本次已在 `docs/modules/rpc/server.md` 新增「安全边界：挂载即暴露全部方法，认证非默认」小节（含网关层/应用层两条路径、secret 为空 fail-closed、paths 收敛建议）。默认值是否收敛（`paths` 默认 `null`→`['/rpc']`）涉及兼容性，另行评估。

## 低危

### L-1 `Statement::orderBy` 方向不白名单

- **证据**：`db/src/Statement.php:512-531`——`$column.' '.strtoupper((string) $direction)` 直接拼接；而 `Criteria::orderBy` 键值形态经 `Sort::of` 强制方向白名单（`db/src/criteria/Sort.php:31-33`，非法方向抛 `InvalidArgumentException`）。同一能力的两条路径校验强度不一致。
- **风险**：底层 `Statement::orderBy(['sort' => $userInput])` 若被应用透传用户输入，方向位可注入 SQL。`Criteria`/`AbstractCrudRepository` 路径不受影响（已白名单）。
- **建议**：`Statement::orderBy` 对齐 `Sort` 的方向白名单；列名交给调用方（见 L-4）。

### L-2 `PhpSession` cookie 属性依赖 php.ini

- **证据**：`web/src/session/PhpSession.php:48` 直接 `session_start()`，cookie 的 httponly/secure/samesite 全部来自 php.ini（PHP 默认 `session.cookie_httponly=0`、`secure=0`、`samesite` 空）；`destroy()` 重建 cookie 时也只是回读 `session_get_cookie_params()`（`PhpSession.php:126-137`）。
- **对照**：PSR-7 主路径 `CacheStoreSession`/`CacheStoreSessionFactory` 的默认是安全的——`cookie_httponly` 默认 `true`、`cookie_samesite` 默认 `Lax`、`cookie_secure` 缺省按请求 scheme 自动（`web/src/session/CacheStoreSessionFactory.php:71-84`、`CacheStoreSession.php:525-544`）。
- **风险**：仅在应用显式改用 `PhpSession`（非默认）且未配 ini 时，会话 cookie 无防护属性。当前 `WebConfiguration` 默认装配 `CacheStoreSessionFactory`（`WebConfiguration.php:576-599`），风险面小。
- **建议**：`PhpSession::start()` 检测 ini 值不安全时告警（与 `CacheStoreSession` 无密钥时的 `trigger_error` 风格一致）。

### L-3 `WEB_ERROR_INCLUDE_STACKTRACE` 默认值偏宽（有生产兜底）

- **证据**：默认 `on_trace_param`（`web/src/WebConfiguration.php:191`）；`?trace` 查询参数存在即在错误响应附堆栈（`web/src/handler/ErrorHandler.php:135-141`，`HttpException` 恒不显示）。
- **兜底**：非开发环境**无论配置什么都强制 `never`** 并告警（`WebConfiguration.php:484-498`）；环境判定 `APP_ENV` **默认 `production`**（`WebConfiguration.php:509-512`）。故实际风险仅存在于误配 `APP_ENV=dev*` 的生产部署。
- **建议**：默认值改 `never`（开发时显式开 `on_trace_param`/`always`），语义更直白；文档提示生产核实 `APP_ENV`。

### L-4 `Sort`/`Criteria` 排序列名无字符集校验

- **证据**：`db/src/criteria/Sort.php:36-49`——列名不校验，`__toString()` 直接拼 `column + direction`；`Criteria::columns`/`groupBy` 同样信任调用方。缓解：经 `MetaModelCriteriaFilter` 的条件与列名要过实体元数据解析（`db/src/criteria/MetaModelCriteriaFilter.php:41-48`，等效白名单）；`RawClause` 是显式逃生舱且文档标注「调用方保证安全」（`db/src/criteria/RawClause.php:17`）。
- **风险**：应用把用户输入直接当排序列名/列名透传时可注入。属「信任边界文档化」问题，业界通行做法是应用层做列名白名单。
- **建议**：db 文档加一节「列名/排序列不得透传用户输入，或按元数据白名单校验」；可选在 `Sort` 提供字符集白名单构造选项。

## 信息级

### I-1 web 会话 cookie 属性（默认路径）✓

- `CacheStoreSessionFactory` 默认：`cookie_httponly=true`、`cookie_samesite='Lax'`、`cookie_secure=null`（按请求 https 自动）、`cookie_lifetime=1800`、`cookie_path='/'`（`web/src/session/CacheStoreSessionFactory.php:56-84`）；
- `CacheStoreSession::setCookie` 显式输出安全属性，不依赖 ini（`web/src/session/CacheStoreSession.php:525-544`）；`SameSite=None` 时不输出该属性以避免浏览器丢弃（`:540-544`）；
- 无签名/加密密钥时构造期 `trigger_error` 提醒（`CacheStoreSession.php:52-57`）；会话 payload 反序列化 `allowed_classes=false` + `__PHP_Incomplete_Class` 丢弃（`:296-317`）；
- 配置面：`application.web.session.*` / `WEB_SESSION_COOKIE_*` env（`web/src/WebConfiguration.php:202-216`），密钥长度有启动期校验（`:142-153`）。
- 例外见 L-2（`PhpSession`）。

### I-2 ProxyGenerator eval 输入面：无远程可控输入 ✓

- `rpc/src/client/ProxyGenerator.php:28-33`——入口 `new ReflectionClass($interfaceName)` 且必须 `isInterface()`，类必须已由 composer autoload 加载（即应用代码）；生成类名 = 短名 + `sha1(FQCN)` 前 8 位（`:162-170`）；
- 拼进生成代码的标识符（方法名、参数名，`:65-97,148-160`）全部来自反射——PHP 词法保证它们是合法标识符；类型经 `TypeGenerator::fromReflectionType` 渲染（`:137-146`）；
- `swoole/src/pool/ConnectionProxyGenerator.php:79-96`、`http-client/src/HttpProxyClientFactory.php:43-44` 同构：输入均为本地已加载类的反射；
- `GeneratedClass::eval()`（`swoole/src/pool/GeneratedClass.php:39-59`）对已存在类跳过（`class_exists` 守卫）。
- **结论**：eval 输入面全部源自本地接口/类定义，无 HTTP/RPC 远程输入进入生成路径。

### I-3 OIDC 与登录重定向现状

- kuiper/web 层**没有** OIDC 端点实现（grep `oidc|OpenId` 无命中；OIDC 在 admin-center 应用侧）。框架内与登录相关的重定向链：`LoginOnly`（`web/src/middleware/LoginOnly.php:28-35`）未登录抛 401 → `UnauthorizedErrorHandler` 302 到 `LoginUrlBuilderInterface::build()`（`web/src/handler/UnauthorizedErrorHandler.php:31-35`）→ `DefaultLoginUrlBuilder` 把**当前请求 URI** urlencode 进 `redirect` 参数（`web/src/handler/DefaultLoginUrlBuilder.php:26-34`）。
- **提示**：kuiper 不提供 login 端点实现，`redirect` 参数的消费方是应用自己的 login 逻辑——应用侧跳转前必须校验目标（仅同源相对路径/白名单域），否则形成开放重定向。建议写入 web 文档。

### I-4 敏感数据掩码与日志 params 的组合语义（已写入 rpc 文档）

- v0.9 客户端与服务端 `AccessLog` 均不记录 params（`rpc/src/client/middleware/AccessLog.php:50-56`、`rpc/src/server/middleware/AccessLog.php:116-135`）；旧分支的 `JSONRPC_CLIENT_LOG_PARAMS` 开关在 v0.9 不存在（grep 全仓无命中，仅 `docs/TODO.md:40` 任务描述引用）——**默认配置下 params 不入日志**；
- `SensitiveDataMaskingMiddleware` 为显式挂载的增强，掩码只作用它自己输出的日志（下游收到原始请求）；覆盖面限制：仅键名子串匹配（camelCase 归一化）、仅字符串值、位置参数（数字键）不参与匹配（`rpc/src/server/middleware/SensitiveDataMaskingMiddleware.php:98-130`）。
- 已写入 `docs/modules/rpc/middleware.md`「SensitiveDataMaskingMiddleware：脱敏覆盖面与日志 params 的组合语义」小节。

### I-5 依赖面 ✓

- `composer audit --locked --no-dev`（lock 与基线同提交）：**No security vulnerability advisories found**；
- symfony 安全下限已收紧（既有条目 ✓，本次复核 composer.json 无回退）。

### I-6 minikube 互操作实验遗留复核（REPORT.md §6，只记录不重做）

- §7「codec 配错的静默失败」→ 已有告警：严格 JSON-RPC codec 探测 v0.8 客户端特征并告警（`rpc/src/RpcServerConfiguration.php:199-202`）✓；
- §6.1「业务错误码二次包装 1011400」→ 框架侧透传链路已具备：`JsonRpcServerException` 在 handler 顶层优先透传（`rpc/src/server/RpcServerRpcRequestHandler.php:59-60`），业务错误码可用其 `errorData`/错误码字段下发；报告中的二次包装是**应用层 catch 过宽**（IpServantImpl 先抛 1011402 又被自身 catch 包一层），另行立条目修应用代码；
- §6.2/6.3（跨版本错误报文解析差异、升级顺序）与 §6.4（HTTP 状态码语义变化）：维持报告结论，滚动升级先升服务端（保持 `RPC_SERVER_CODEC=tars`）再升客户端。

### I-7 db 值参数化覆盖 ✓

- 条件值全部参数化：`ExpressionClause` 生成 `column op ?` / `column IN (?,?,...)`，值走 bind 数组（`db/src/Criteria.php:562-580`）；`Statement::set` 文档已修（既有条目 ✓）；
- `RawClause` 构造期校验占位符数量与绑定值一致（含引号内 `?` 不误判，`db/src/criteria/RawClause.php:28-71`）✓。

## 本次产出物

- 报告：`docs/reviews/security-audit-2026-12-04.md`（本文件）
- rpc 文档补充：`docs/modules/rpc/server.md`（安全边界小节）、`docs/modules/rpc/middleware.md`（掩码与日志 params 语义小节）
- Part B（Actions SHA pinning）：`.github/workflows/` 5 个 workflow 的全部 13 处远程 uses 改为 commit SHA pinning（SHA 对照表见下节），workflow 语义不变

## Part B：Actions SHA 对照表

查询方式：`git ls-remote https://github.com/<owner>/<repo>.git 'refs/tags/<major>'`（annotated tag 取 peeled `^{}` 指向的 commit），均为 2026-12-04 各 major tag 当前指向。

| Action | 之前 | SHA（pin 后） | 版本 | 出现位置 |
|---|---|---|---|---|
| `actions/checkout` | `@v4` | `11d5960a326750d5838078e36cf38b85af677262` | v4 | test ×2、coverage、deps-weekly、split-release、docs-deploy |
| `shivammathur/setup-php` | `@v2` | `eb7c497e18156a6bbabfef1d3a82760b9eda3962` | v2（2.40.0，annotated tag 取 peeled commit） | test ×2、coverage、deps-weekly |
| `actions/upload-artifact` | `@v4` | `ea165f8d65b6e75b540449e92b4886f43607fa02` | v4 | coverage |
| `actions/setup-node` | `@v4` | `49933ea5288caeca8642d1e84afbd3f7d6820020` | v4 | docs-deploy |
| `extractions/setup-just` | `@v2` | `dd310ad5a97d8e7b41793f8ef055398d51ad4de6` | v2（2.0.0） | deps-weekly |

- `uses: ./.github/workflows/coverage.yml`（deps-weekly 的可复用 workflow 引用）属仓库内引用，按惯例不 pin；
- 验证：actionlint 1.7.12 对 5 个 workflow 校验通过（0 错误 0 警告）；
- 升级方式：后续升级时改 SHA 并同步更新行尾注释的版本号。

## 未修事项清单（建议另立条目）

1. M-1：RPC INTERNAL_ERROR message 通用化（框架改动）
2. M-2：`application.rpc.server.paths` 默认值收敛评估（兼容性权衡）
3. L-1：`Statement::orderBy` 方向白名单
4. L-2：`PhpSession` ini 安全校验告警
5. L-3：`WEB_ERROR_INCLUDE_STACKTRACE` 默认值改 `never`
6. L-4：db 文档补「列名信任边界」+ 可选列名字符集校验
7. I-3：web 文档补「login redirect 参数校验」提示
