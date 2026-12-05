# kuiper/task 收尾质量轮文档审校报告（2026-12-05，第二轮）

审校对象：`docs/modules/task/index.md`（834 行）、`docs/modules/runtime/index.md`
分支：`wenbinye/task-final`（自 `wenbinye/task-integration` 切出，merge `wenbinye/task-align` 152aff4a 定稿）
核实依据：`task/src/` 全量源码 + `task/composer.json`
本轮代码修复：audit-01（db/redis 生命周期事件）、audit-02（db/redis 埋点）、audit-03（消费池记账清理）——文档随修随同步
第一轮报告：[task-doc-audit-2026-12-05.md](task-doc-audit-2026-12-05.md)（P1 节 rigor）

## 一、改动清单

### 文档改动（`docs/modules/task/index.md` + `docs/guide/migration-v0.9.md`）

| # | 位置 | 改动 |
|---|---|---|
| 1 | 重试映射表 db / redis 两行 | 判定口径 `attempts >= maxRetries` → `attempts > maxRetries`（align 152aff4a 后文档旧口径） |
| 2 | 重试上限语义段 | 「beanstalkd 与 file 两驱动对称……db / redis 待后续版本统一」改写为**四驱动统一 N+2 口径**（`计数 > maxRetries`） |
| 3 | 能力矩阵脚注 | 错字「把 redis 的 priority 从 ✗ 翻为 ✗→✓」→「翻为 ✓」 |
| 4 | 失败生命周期事件节 | 「两个驱动（beanstalkd / file）统一派发」→ 四驱动统一派发；`DISPOSITION_BURIED` 取值扩为 beanstalkd / db / redis 三驱动 bury（audit-01 随修同步） |
| 5 | 任务链路埋点节 | 「安装且启用 otel 后自动生效」明确为**四个消费驱动自动生效**（audit-02 随修同步） |
| 6 | migration-v0.9.md 重试语义变化段 | 同步四驱动口径（此前只写 beanstalkd / file；db / redis 早期 `>=` 判定一并说明） |

### 代码改动（详见对应 commit）

| commit | 内容 |
|---|---|
| `e49a7ff5` | align 后文档口径同步（上表 1-3、6） |
| `bd8b5be8` | audit-01：DbQueue/RedisQueue 四处置点补 TaskProcessedEvent / TaskFailedEvent 派发（上表 4） |
| `d12aaa57` | audit-02：DbQueue/RedisQueue 补 TaskTelemetry 接线（PRODUCER/CONSUMER span + traceContext 注入/提取，上表 5） |
| `97c83645` | audit-03：TaskConsumerPool 主动停/停止路径补清理 workerForkTimes / crashCounts（行为无影响，记账卫生） |

## 二、核实对照表（文档值 vs 代码值，逐项 file:line）

### 2.1 配置键与默认值（P2/P3/Phase0 增量节）

#### beanstalkd 增强（多端点 / SRV / FailRetry）

| 文档值 | 代码值 | 结论 |
|---|---|---|
| `TASK_BEANSTALK_SRV_NAME` 未设置默认；按 `TASK_BEANSTALK_PORT` 过滤、尾点处理、空解析 fail-fast | `task/src/BeanstalkTaskConfiguration.php:90`、`task/src/beanstalk/SrvEndpointResolver.php:47-70`（`rtrim($target, '.')` :63） | ✓ |
| `TASK_BEANSTALK_ENDPOINTS` 逗号分隔 `host:port` | `BeanstalkTaskConfiguration.php:84`；解析 `BeanstalkTaskConfiguration.php:175-196`（非法格式装配期抛异常） | ✓ |
| 单端点默认 `127.0.0.1` / `11300` | `BeanstalkTaskConfiguration.php:68,73` + `BeanstalkQueue.php:130`（`$port = 11300`） | ✓ |
| 端点优先级 SRV > ENDPOINTS > HOST/PORT | `BeanstalkTaskConfiguration.php:163-176`（srvName 命中即返回） | ✓ |
| 连接失败/基础设施错误切换候选，冷却 5s；冷却不挡投递；`JOB_TOO_BIG` 等确定性错误直接抛 | `BeanstalkQueue.php:134`（`$failureCooldown = 5`）、`:229-240`（ConnectionException / `InfrastructureError::isInfrastructure` 分流）、`:483`（冷却表写入）、`:243`（全部冷却仍尝试最后候选后抛） | ✓ |
| stat 优先最近成功投递实例，降级查候选，查无返回 null | `BeanstalkQueue.php:281-311`（`statCandidates` :450 起） | ✓ |
| 消费固定主端点 | `BeanstalkQueue.php:416+`（reserve 用 endpoints[0] 连接） | ✓ |
| `TASK_BEANSTALK_FAIL_STRATEGY=retry` 默认关闭（bury）；`TASK_BEANSTALK_MAX_FAILURE_RETRIES` 默认 5 | `BeanstalkTaskConfiguration.php:96,101`；解析 `BeanstalkTaskConfiguration.php:198-212`（非 `retry` 值→null）；`task/src/beanstalk/FailRetry.php:33`（`maxRetries = 5`） | ✓ |
| FailRetry 退避 `15s × 2ⁿ`、位移封顶 8 次、上限 1h；基数/上限未暴露 env | `FailRetry.php:37,41`（`base = 15` / `cap = 3600`）、`:48-53`（`1 << min($retries, 8)`）；`BeanstalkTaskConfiguration.php:205-210`（只构造 maxRetries） | ✓ |

#### 消费编排池（task-worker-pool）

| 文档值 | 代码值 | 结论 |
|---|---|---|
| `TASK_POOL_TUBES` 数字或 `default=2&important=4`，默认 `1`，必须含默认 tube | `task/src/consumer/TaskPoolConfiguration.php:56,155-168`（缺省返回 `1`）、`task/src/consumer/PoolOption.php:167-171`（不含默认 tube 抛异常） | ✓ |
| `TASK_POOL_MAX_JOB_REQUEST` 默认 `1000` | `TaskPoolConfiguration.php:58,90` | ✓ |
| `TASK_POOL_DRAIN_TIMEOUT` 默认 `10`，超时升级 SIGKILL | `TaskPoolConfiguration.php:60,91`；`TaskConsumerPool.php:308-328`（deadline 后 SIGTERM 重发 + 一次 SIGKILL） | ✓ |
| `TASK_POOL_HEALTH_FILE` 未设置禁用健康检查 | `TaskPoolConfiguration.php:62,92`；`TaskConsumerPool.php:274,292-300`（null 即跳过） | ✓ |
| `TASK_POOL_PID_PATH` 未设置；pid 文件按 tube 名命名 | `TaskPoolConfiguration.php:64,93`；`PoolOption.php:254-266`（`task-pool-{tubes}.pid`） | ✓ |
| `TASK_POOL_ENDPOINT_REFRESH_INTERVAL` 默认 `30` | `TaskPoolConfiguration.php:66,94`、`PoolOption.php:61` | ✓ |
| `TASK_POOL_SLEEP_INTERVAL` 默认 `1` | `TaskPoolConfiguration.php:68,95`、`PoolOption.php:63` | ✓ |
| 端点自愈：SRV 每 30s diff，空解析不变更 | `TaskConsumerPool.php:192-205`（`[] === $endpoints` 早退）+ `SlotPlanner::plan` :41-43 | ✓ |
| 短命崩溃：同槽位连续 5 次 1s 内 → master exit(1) | `TaskConsumerPool.php:49`（`MAX_SHORT_CRASHES = 5`）、`:356-368` | ✓ |
| 健康检查：全部 worker 120s 无消费 → exit(1)，含启动宽限期 | `task/src/consumer/HealthFile.php:27`（`STALENESS_LIMIT = 120`）、`TaskConsumerPool.php:292-300`（`startedAt + STALENESS_LIMIT` 宽限） | ✓ |
| 仅 `TASK_DRIVER=beanstalkd` 装配 pool bean | `TaskPoolConfiguration.php:72-74` | ✓ |
| pool 命令非 beanstalkd 驱动明确报错 | `task/src/command/TaskPoolWorkerCommand.php:83-86` | ✓ |
| `--stop` 向 pidfile master 发 SIGTERM；drainTimeout 内轮询退出 | `TaskConsumerPool.php:143-162` | ✓ |

#### db 驱动（MySQL 8）

| 文档值 | 代码值 | 结论 |
|---|---|---|
| `TASK_DRIVER=db` 显式启用；kuiper/db 缺失装配期抛异常指引 composer require | `task/src/DbTaskConfiguration.php:74-79` | ✓ |
| 无 `ConnectionInterface` bean 装配期抛异常提示配置 database | `DbTaskConfiguration.php:114-116` | ✓ |
| `TASK_DB_TABLE` 默认 `kuiper_task` | `DbTaskConfiguration.php:61`、`task/src/DbQueue.php:70,95`（`DEFAULT_TABLE`） | ✓ |
| `TASK_DB_TUBES` 逗号分隔默认 `default` | `DbTaskConfiguration.php:66,148-159` | ✓ |
| 框架不自动建表，DDL 见文档；DDL 列与索引（idx_task_poll / reclaim / cleanup） | `task/tests/fixture/DbTaskTableTrait.php:22-52`（测试建表同款 DDL） | ✓ |
| 抢占 `SELECT ... FOR UPDATE SKIP LOCKED` 短事务；ORDER BY priority, id | `DbQueue.php:285-317`（`reserve()` :293-296 SQL） | ✓ |
| 租约回收 `reserved_at + ttr <= now` → ready、timeouts+1；每轮消费开头 | `DbQueue.php:219-226`；`consume()` :148-168（开头调用） | ✓ |
| task-cleanup 默认 7 天 / `--buried-days` / `--dry-run` / `--kick=<id>`；仅 db 驱动注册 | `task/src/command/TaskCleanupCommand.php:71-74`（默认 `'7'`）、`:105-125`（kick）；注册 `DbTaskConfiguration.php:90-97`（`CLEANUP_COMMAND` :71） | ✓ |
| `--kick` 对照 beanstalkd kick：attempts 保留、kicks +1 | `DbQueue.php:265-271`（`kicks = kicks + 1`） | ✓ |
| `TASK_POLL_INTERVAL` 默认 1（db 驱动复用） | `task/src/command/TaskWorkerCommand.php:59,104-112` | ✓ |
| stat 映射：attempts→releases 十字段；ready + available_at 未到期 → delayed | `DbQueue.php:189-209`、`:448-452`（`statState`） | ✓ |

#### redis 驱动

| 文档值 | 代码值 | 结论 |
|---|---|---|
| `TASK_DRIVER=redis`；ext-redis 优先、predis 兜底；都缺失装配期抛异常 | `task/src/RedisTaskConfiguration.php:109-114`、`:233-264`（`extension_loaded('redis')` 分支） | ✓ |
| `TASK_REDIS_DSN` 支持 `redis://:password@host:port/db` 与 `rediss://` TLS；解析失败 fail-fast | `RedisTaskConfiguration.php:70,207-222`（parse_url 失败抛异常）、`:224-235`（`tls://` 前缀） | ✓ |
| 分项 `TASK_REDIS_HOST/_PORT/_PASSWORD/_DATABASE` | `RedisTaskConfiguration.php:75-91`、`:178-186`（HOST 命中即走分项） | ✓ |
| 未配置复用容器 `\Redis` bean（TracingRedis 子类一并复用） | `RedisTaskConfiguration.php:187-194`（instanceof 判断） | ✓ |
| 都没有默认 `redis://127.0.0.1:6379` | `RedisTaskConfiguration.php:196`、`:226-227`（host/port 缺省） | ✓ |
| 建连超时 2s 快速失败 | `RedisTaskConfiguration.php:106`（`CONNECT_TIMEOUT_SECONDS = 2.0`）、`:235` | ✓ |
| `TASK_REDIS_PREFIX` 默认 `kuiper:task:` | `RedisTaskConfiguration.php:96`、`task/src/RedisQueue.php:97`（`DEFAULT_PREFIX`） | ✓ |
| `TASK_REDIS_TUBES` 逗号分隔默认 `default` | `RedisTaskConfiguration.php:101,270-281` | ✓ |
| 键结构 seq/ready/delayed/processing/buried/index | `RedisQueue.php` key 方法（`readyKey` 等）；index 值 `{tube}\0{member}`（`RedisQueue.php` put 脚本 `ARGV[5]..'\0'..member`） | ✓ |
| member 8 段 `{id}:{ttr}:{attempts}:{reserves}:{timeouts}:{buries}:{kicks}:{payload}` | `RedisQueue.php:119`（`MEMBER_PATTERN`）+ `:121-131`（LUA_PUT 拼装） | ✓ |
| Lua 原子：抢占 / 搬运 / 回收 / ack / retry / bury / kick / purge；ZREM 先到先得多实例安全 | `RedisQueue.php` 九脚本 `:121-230`；回收 `:438-456`、搬运 `:466-478` | ✓ |
| at-least-once：处理超 ttr 回收重投，处理器需幂等 | `RedisQueue.php` ack 租约过期分支 `:589-593`（`lease expired during processing, result discarded`） | ✓ |
| 不支持 Redis Cluster（跨 slot Lua）；stat ready 定位用 LPOS 要求 ≥ 6.2 | Lua KEYS 跨 tube 键 + index；`RedisQueue.php:700`（`lPos`）、`:866+`（LPOS 实现，注释 redis-server >= 6.2） | ✓ |
| priority ✗：FIFO LIST，put 带 priority 显式抛 | `RedisQueue.php:296-307`（capabilities 注释）+ `assertPutOptions` | ✓ |
| buried 保留策略：`purgeBuried(N)` / `countBuried(N)` 不自动清理 | `RedisQueue.php:391-409`、`:410-418` | ✓ |
| 投递→消费延迟 = TASK_POLL_INTERVAL + 延迟搬运轮询 | `RedisQueue.php:293-314`（consume 先 moveDelayed 后 reserve，空转返回） | ✓ |

#### 任务链路埋点（本轮 audit-02 后四驱动）

| 文档值 | 代码值 | 结论 |
|---|---|---|
| PRODUCER/CONSUMER span + `messaging.process.messages` 计数 + 耗时直方图 | `task/src/telemetry/TaskTelemetry.php:77-115`（startPublish）、`:129-171`（startProcess）、`:173-190`（endProcess 指标） | ✓ |
| kuiper/otel suggest 可选，未安装零装配（class_exists 探测） | `TaskTelemetry.php:69-72`（`create()`）；接线 `FileTaskConfiguration.php:95`、`BeanstalkTaskConfiguration.php:139`、`DbTaskConfiguration.php:122-124`、`RedisTaskConfiguration.php:145-147`、`TaskPoolConfiguration.php:103` | ✓ |
| traceparent 注入 `AbstractTask` 槽位随 serialize 跨进程；消费端提取接续 | `task/src/AbstractTask.php:57-67`；四驱动 put/processReserved（file `FileQueue.php:123-127,254`、beanstalkd `BeanstalkQueue.php:205-209,339`、db `DbQueue.php:116-121,360`、redis `RedisQueue.php:268-275,544`） | ✓ |
| 自定义 TaskInterface（不继承 AbstractTask）退化为自起新 trace | `FileQueue.php:254` 等（`instanceof AbstractTask` 才提取） | ✓ |
| 冲刷：批量 50 或 30s | `TaskTelemetry.php:51-52`（`flushBatchSize = 50` / `flushIntervalSeconds = 30`） | ✓ |

### 2.2 能力位矩阵（五后端逐格对照）

| 能力位 | swoole | file | beanstalkd | db | redis | 代码依据（capabilities()） |
|---|---|---|---|---|---|---|
| `delay` | ✗ | ✓ | ✓ | ✓ | ✓ | `Queue.php:59` / `FileQueue.php:146-153` / `BeanstalkQueue.php:253-260` / `DbQueue.php:157-164` / `RedisQueue.php:302-309` |
| `priority` | ✗ | ✗ | ✓ | ✓ | ✗ | 同上 |
| `tube` | ✗ | ✗ | ✓ | ✓ | ✓ | 同上 |
| `ttr` | ✗ | ✗ | ✓ | ✓ | ✓ | 同上 |
| `stat` | ✗ | ✗ | ✓ | ✓ | ✓ | 同上 |
| `onFinish` | ✓ | ✗ | ✗ | ✗ | ✗ | `Queue.php:64`（swoole 原生 finish） |

声明真必须有实现：db ttr → `reserved_at + ttr` 租约回收（`DbQueue.php:219`）；redis ttr → LUA_RECLAIM 租约回收（`RedisQueue.php:438`）；db priority → `ORDER BY priority` 抢占（`DbQueue.php:295`）。
声明假必须 fail-fast：`assertPutOptions`（`AbstractQueue.php:130-144`），四驱动 put 开头调用（`FileQueue.php:118` / `BeanstalkQueue.php:198` / `DbQueue.php:105` / `RedisQueue.php:258`）。

### 2.3 重试口径（四驱动统一 N+2）

| 驱动 | 判定 | 代码 |
|---|---|---|
| beanstalkd | `releases > maxRetries` 才 bury | `BeanstalkQueue.php:352` |
| db | `attempts > maxRetries` 才 buried | `DbQueue.php:375` |
| redis | `attempts > maxRetries` 才 buried | `RedisQueue.php:558` |
| file | `attempts > maxRetries` 才落失败文件 | `FileQueue.php:294` |
| FailRetry（beanstalkd 普通异常可选重试） | `releases <= failRetry->maxRetries` 重投（等价 `>` 兜底），退避 `base × 2^releases` | `BeanstalkQueue.php:383-384`、`FailRetry.php:48-53` |

跨驱动固化测试：`task/tests/CrossDriverConsistencyTest.php`（maxRetries=1 恰好运行 3 次，三驱动同断言）。

### 2.4 五驱动使用指南示例 API 核对

| 示例 | 核对点 | 结论 |
|---|---|---|
| `#[TaskProcessor(SendMailTaskProcessor::class)]` 标注任务类 | attribute `task/src/attribute/TaskProcessor.php`（name 参数为处理器类名，`AbstractQueue::getProcessor` :107-113 反射消费） | ✓ |
| 处理器 `implements ProcessorInterface`、`process(TaskInterface)` 无返回类型、返回非 null 触发回传 | `ProcessorInterface.php:23-27`（`@return mixed|void`）；回传 `AbstractQueue::dispatch` :92-95 → `finishResult` | ✓ |
| 控制器注入 `QueueInterface` 投递 | 四驱动配置都注册 `QueueInterface::class` bean | ✓ |
| `new PutOptions(delay: 60, priority: 10, tube: 'mail')` | `PutOptions.php:40,45,51`（命名参数齐全）；能力错配 fail-fast | ✓ |
| `instanceof QueueStatInterface` 探测后 `stat($handle)` | db / redis / beanstalkd 队列 bean 同时实现（`DbQueue.php:61`、`RedisQueue.php:87`、`BeanstalkQueue.php:69`）；file / swoole 不实现 | ✓ |
| `php bin/console task-worker` 各驱动节示例 | `task-worker` / `task-worker-pool` 经 `component-scan: kuiper\task\command\`（`task/composer.json` extra.kuiper）恒注册；db 驱动节的 `task-cleanup` 仅 db 配置注册（`DbTaskConfiguration.php:90-97`） | ✓ |
| db 驱动节建表 DDL | 与 `DbTaskTableTrait` 测试建表逐列一致 | ✓ |
| redis 驱动节 `composer require predis/predis`（或 ext-redis） | `task/composer.json` suggest（`ext-redis` / `predis/predis` 二选一） | ✓ |

### 2.5 runtime 文档结论

`docs/modules/runtime/index.md` 无 task 相关增量节（P2/P3/Phase0 的 task
改动全部落在 task 组件文档；runtime 侧的 `SERVER_MODE` / runner 语义与本轮
改动无交集）——本轮无需改动，亦无发现 stale。

## 三、集成测试盘点（驱动 × 场景 × 测试名 × 类型）

类型说明：**真实服务** = 连真实 beanstalkd/MySQL/redis，不可用整类 skip；
**单测** = 无外部依赖（stub / 内存 / 临时文件）。

| 驱动 | 场景 | 测试类（task/tests/） | 类型 |
|---|---|---|---|
| file | 投递往返 / 顺序 / 去重 | FileQueueTest::testConsumeDispatchesTaskAndCleansUpFiles、testConsumeProcessesTasksInOrder、testConsumeDeduplicatesIdenticalSerializedTasks | 单测（临时目录） |
| file | 延迟投递 | FileQueueTest::testDelayedTaskIsSkippedUntilAvailable | 单测（注入时钟） |
| file | 重试 N+2 / 毒任务失败队列 | FileQueueTest::testRetryExceptionRequeuesWithAttemptsUntilExhausted、testConsumeMovesFailedTaskToFailedQueue、testCorruptedLineMovesToFailedQueue | 单测 |
| file | 优雅退出 / 崩溃残留回收 | FileQueueTest::testGracefulStopWritesBackRemainingTasks、testGracefulStopBeforeFirstTaskKeepsWholeBatch、testConsumeRecoversAbandonedProcessingFile | 单测 |
| file | 生命周期事件 / trace 传播 | TaskLifecycleEventTest（7 用例）、TaskTracePropagationTest::testFileQueue*（2 用例） | 单测 |
| file | e2e（进程形态 + task-worker 命令） | e2e/ProcessTaskE2eTest | 单测（子进程跑 fixture 应用） |
| beanstalkd | 投递往返 / payload | BeanstalkQueueTest::testPutAndConsumeRoundTrip、testPutPayloadIsSerializedTaskDto | 真实服务 |
| beanstalkd | 延迟 / 优先级 | BeanstalkQueueTest::testDelayedTaskStaysInDelayedState、testPriorityOrdering | 真实服务 |
| beanstalkd | 重试 N+2（releases） / 毒任务 / 毒 payload | BeanstalkQueueTest::testRetryExceptionReleasesThenBuriesWhenExhausted、testUnhandledExceptionBuriesJob、testCorruptedPayloadBuriesJob | 真实服务 |
| beanstalkd | stat / tube 隔离 / 能力位 fail-fast | BeanstalkQueueTest::testStatMapsBeanstalkJobStats、testTubeIsolation、testCapabilitiesDeclareFullSemanticsWithoutOnFinish、testPutRejectsOnFinishCapabilityMismatch、testPutFailsFastWhenProcessorNotFound | 真实服务 |
| beanstalkd | 多端点故障转移 / SRV | BeanstalkQueueFailoverTest、beanstalk/SrvEndpointResolverTest（stub DNS 单测） | 真实服务 + 单测 |
| beanstalkd | FailRetry / 基础设施错误分类 | BeanstalkQueueFailRetryTest、beanstalk/FailRetryTest、beanstalk/InfrastructureErrorTest | 真实服务 + 单测 |
| beanstalkd | 生命周期事件 / trace 传播 | BeanstalkQueueEventTest、TaskTracePropagationTest::testBeanstalkQueue* | 真实服务 |
| beanstalkd | 消费编排池（fork / 槽位 / 自愈） | consumer/TaskPoolWorkerForkTest、consumer/SlotPlannerTest、consumer/PoolOptionTest、consumer/HealthFileTest | 单测（真实 fork） |
| beanstalkd | 编排池 e2e（多端点 × 多 tube） | e2e/BeanstalkPoolE2eTest | 真实服务 + fork |
| db | 投递往返 / payload / 延迟 / 优先级 | DbQueueTest::testPutAndConsumeRoundTrip、testPutPayloadIsSerializedTaskDto、testDelayedTaskNotConsumableUntilAvailableAt、testPriorityOrdering | 真实服务 |
| db | 重试 N+2 / 边界（0/1） | DbQueueTest::testRetryExceptionRequeuesThenBuriedWhenExhausted、testRetryZeroMaxRetriesStillRunsTwice、testRetryKeepsOriginalPriority | 真实服务 |
| db | 毒任务 / 毒 payload / stat / kick / 清理 | DbQueueTest::testUnhandledExceptionBuriesTask、testCorruptedPayloadBuriesTask、testStatMapsRowFields、testKickMovesBuriedBackToReady、testPurgeBuriedDeletesOnlyExpiredRows、TaskCleanupCommandTest | 真实服务 |
| db | 租约回收 / SKIP LOCKED 并发 / 双进程 | DbQueueTest::testLeaseReclaimRollsBackExpiredReserved、testConcurrentReserveSkipsLockedRows、testTwoWorkersConsumeWithoutDuplication | 真实服务 + fork |
| db | tube 隔离 / 多 tube / 能力位 | DbQueueTest::testTubeIsolation、testMultipleTubesConsumed、testCapabilitiesDeclareFullSemanticsWithoutOnFinish、testPutRejectsOnFinishCapabilityMismatch、testPutFailsFastWhenProcessorNotFound | 真实服务 |
| db | 生命周期事件 / trace 传播 | DbQueueTest::testLifecycleEventsDispatchedAtDisposalPoints（本轮 audit-01 补）、TaskTracePropagationTest::testDbQueue*（本轮 audit-02 补） | 真实服务 |
| redis | 投递往返 / member 结构 / 延迟 ZSET | RedisQueueTest::testPutAndConsumeRoundTrip、testPutMemberIsPrefixedSerializedTaskDto、testPutDelayGoesToDelayedZSet、testDelayedTaskNotConsumableBeforeDue、testDelayedTaskMovedAndConsumedAfterDue、testMoveDelayedOnlyTransfersDueTasks | 真实服务 |
| redis | 重试 N+2 / 边界（0/1） / 毒任务 / 毒 payload | RedisQueueTest::testRetryExceptionRetriesWithBackoff、testRetryZeroMaxRetriesStillRunsTwice、testRetryOneMaxRetriesRunsThreeTimes、testNormalExceptionBuried、testPoisonPayloadBuried | 真实服务 |
| redis | stat / kick / 清理 / 租约回收 | RedisQueueTest::testStatLifecycle、testStatReturnsNullAfterSuccess、testKickMovesBuriedBackToReady、testPurgeBuriedDeletesOnlyExpired、testReclaimExpiredLeases、testStatAndConsumeAfterLeaseReclaim | 真实服务 |
| redis | tube 隔离 / 能力位 fail-fast | RedisQueueTest::testTubeIsolationAndMultiTubeConsume、testConsumeOnlyConfiguredTubes、testPutWithPriorityFailsFast、testPutWithOnFinishFailsFast、testPutWithoutProcessorFailsFast、testCapabilitiesDeclaration | 真实服务 |
| redis | 并发搬运 / 双进程（fork 双实例） | RedisQueueTest::testConcurrentMoveDelayedIsAtomicAcrossConnections、testTwoWorkersMoveDelayedWithoutDuplication、testTwoWorkersConsumeWithoutDuplication | 真实服务 + fork |
| redis | 生命周期事件 / trace 传播 | RedisQueueTest::testLifecycleEventsDispatchedAtDisposalPoints（本轮 audit-01 补）、TaskTracePropagationTest::testRedisQueue*（本轮 audit-02 补） | 真实服务 |
| 三驱动 | 跨驱动一致性（同断言集） | CrossDriverConsistencyTest（本轮新增，5 场景 × 3 驱动 = 15 用例） | 真实服务 |
| swoole | 投递 / task 回调 / e2e | QueueTest、TaskEventTest、e2e/SwooleTaskE2eTest | 单测（StubSwooleServer）+ 协程 e2e |
| 装配 | 驱动选择 / 配置 / 命令 | TaskDriversTest、TaskDriverSelectionTest、TaskConfigurationTest、TaskWorkerCommandTest | 单测 |
| 埋点 | span / 指标 / 冲刷 | telemetry/TaskTelemetryTest | 单测（InMemory exporter） |

测试面统计（本轮定稿后）：task 包 33 个测试类，新增 CrossDriverConsistencyTest
（15 用例）与 db/redis 生命周期、trace 用例共 8 个；全量 phpunit 4474 用例（基线 4455 → +19：audit-01/02 各 2 个 + 跨驱动 15 个）。

## 四、发现并修复的问题（同 P1 轮标准）

| # | 问题 | 修复 |
|---|---|---|
| 1 | align 后 db/redis 重试口径文档未同步（映射表 `>=` + 「待统一」段落） | e49a7ff5：映射表翻 `>`，重写上限语义段为四驱动统一 |
| 2 | db/redis 驱动缺生命周期事件派发（文档承诺与代码不符，跨驱动语义漂移） | bd8b5be8（audit-01）：四处置点派发 + 事件类 docblock + docs + 测试 |
| 3 | db/redis 驱动缺埋点与 traceContext 链路（docs「自动生效」未限定驱动的承诺不成立） | d12aaa57（audit-02）：构造接线 + put/consume 埋点 + docs + 测试 |
| 4 | 能力矩阵脚注错字「✗ 翻为 ✗→✓」 | e49a7ff5 |
| 5 | 消费池移除路径记账残留（workerForkTimes / crashCounts 不对称清理） | 97c83645（audit-03） |

## 五、未修观察项（判断依据）

| # | 观察 | 不修依据 |
|---|---|---|
| 1 | 重试日志最后一次会打出超界值（beanstalkd `release 6/5`、db/redis/file `attempt 7/6`） | 四驱动**一致**（同为「本次运行序/上限」的 N+2 口径自然结果），无漂移；改文案破坏逐字对齐且无行为影响 |
| 2 | fork 子进程在 master 旧信号 handler 窗口期收到 SIGTERM 会晚一拍退出 | 窗口微秒级；drain 循环超时重发 SIGTERM + SIGKILL 兜底，无孤儿风险 |
| 3 | file 驱动支持 `application.task.queue_path` 配置键 + env 覆盖，db/redis/beanstalkd 仅 env | 各驱动节文档如实记载（file 节写配置键、其余写 env）；统一补配置键属接口面扩展，超出收尾轮 scope |
| 4 | `kick(TaskHandle)` 仅 db/redis 暴露，beanstalkd 走原生协议 kick | QueueStatInterface 冻结面不含 kick；beanstalkd 原生运维工具（beanstalkd-cli 等）覆盖，收尾轮不加新 API 面 |
| 5 | cache/src、http-client/src 有 3 个 phpstan 报错（本 worktree 依赖版本差异触发） | 非 task 包、基线就存在（stash 对照验证）、本轮未触碰 |
