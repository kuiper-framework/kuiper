# TODO

<!--
格式约定：
- [ ] #<id>: **主题**（YYYY-MM-DD 姓名登记）：
- [x] #<id>: **主题**（YYYY-MM-DD 姓名登记；YYYY-MM-DD，姓名 执行）：

登记段用「日期 + 空格 + 姓名 + 登记」，执行段用「；日期 + 逗号 + 姓名 + 执行」。
未完成条目按登记日期倒序排列在「未完成」段，已完成条目移到「已完成」段。
-->

## 未完成


- [ ] #3: **补齐 db 包测试（109 源码 : 2 测试）**（2026-11-30 Ye Wenbin 登记）：
  - 现状：`db/src/` 109 个 PHP 文件，`db/tests/` 原仅 2 个测试文件（converter、sharding 两个目录）；
    `AbstractCrudRepository`、`TransactionManager`、`attribute/`（Entity/Column 等 15 个）仍无测试
  - 需求：按重要性补齐——QueryBuilder/Criteria（已完成，见进展）、AbstractCrudRepository、
    TransactionManager 优先，attribute 解析次之
  - 进展（2026-11-30）：CriteriaTest（13 用例）、QueryBuilderTest（7 用例）、
    SingleConnectionPoolTest（2 用例）已补；测试中发现并修复
    `Statement::orderBy` 的列方向映射 bug（Aura 期望扁平字符串，
    原实现传映射导致生成 `ORDER BY DESC` 这种缺列名的坏 SQL）；
    AbstractCrudRepository 与 TransactionManager 仍待补（需连接层 mock）

## 已完成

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
