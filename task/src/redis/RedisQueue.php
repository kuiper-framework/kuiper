<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\task\redis;

use kuiper\task\AbstractQueue;
use kuiper\task\AbstractTask;
use kuiper\task\ConsumerInterface;
use kuiper\task\event\TaskFailedEvent;
use kuiper\task\event\TaskProcessedEvent;
use kuiper\task\exception\RetryException;
use kuiper\task\PutOptions;
use kuiper\task\QueueStatInterface;
use kuiper\task\TaskCapabilities;
use kuiper\task\TaskEvent;
use kuiper\task\TaskHandle;
use kuiper\task\TaskInterface;
use kuiper\task\TaskStat;
use kuiper\task\telemetry\TaskTelemetry;
use Predis\ClientInterface;
use Psr\Log\NullLogger;

/**
 * 任务队列（redis 驱动）：任务落 redis 结构（Laravel queue 的成熟模式）.
 *
 * 键结构（按 tube 分前缀，{@see QueueStatInterface} 状态定位全 O(1)）：
 *  - `{prefix}seq`               INCR 计数器（任务 id，{@see TaskHandle}）
 *  - `{prefix}ready:{tube}`      LIST   待消费（LPUSH 投递 / RPOP 消费，FIFO）
 *  - `{prefix}delayed:{tube}`    ZSET   延迟任务（score = 到期时间戳）
 *  - `{prefix}processing:{tube}` ZSET   消费中（score = 租约到期时刻 = reserve 时刻 + ttr）
 *  - `{prefix}buried:{tube}`     ZSET   毒任务（score = 埋葬时刻，保留期清理依据）
 *  - `{prefix}index`             HASH   id → `{tube}\0{member}`（stat 定位）
 *
 * 任务 member（全局唯一，投递后不变，重试/回收只改结构归属与计数前缀）：
 *
 *      `{id}:{ttr}:{attempts}:{reserves}:{timeouts}:{buries}:{kicks}:{serialize(task)}`
 *
 * 前 7 段为驱动元数据（Lua 侧 string.match 解析；payload 是
 * serialize(TaskInterface) 强类型 DTO，与 file/beanstalkd/db 同源，以
 * 类型字母开头不会被误吞进数字段）。生命周期计数内嵌 member，单一
 * 数据源：任务移动与 index 更新同在一个 Lua 脚本内完成（redis 单线程
 * 执行脚本保证原子），无旁路状态。
 *
 * 原子性论证（多实例并发安全是硬要求）：
 *  - **抢占**：RPOP ready（原子弹出）→ ZADD processing（登记租约）→
 *    HSET index 在同一 Lua 脚本内执行，同一任务只会被一个实例取走；
 *  - **延迟搬运**（delayed → ready）：ZRANGEBYSCORE 只观察候选集，
 *    所有权判定在 ZREM——返回 1 的实例独得该 member（0 则跳过），
 *    两实例并发搬运同一到期任务绝不会重复入队；
 *  - **租约回收**（processing → ready）：同款 ZREM 先到先得，
 *    多实例并发回收同一超租约任务只回滚一次；
 *  - redis 的 Lua 脚本串行执行（单实例语义），脚本不访问 KEYS 之外的键
 *    （不支持 Redis Cluster 的跨 slot 多键脚本——集群部署需按 hash tag
 *    规划键，本期不支持，见组件文档）.
 *
 * 语义映射（对照 beanstalkd / db 驱动）：
 *  - put → delay>0 进 delayed ZSET、否则 LPUSH ready（返回 INCR id）；
 *  - consume → 每轮开头回收超租约任务（{@see reclaimExpiredLeases()}，
 *    由 task-worker 轮询顺带执行），循环内 reserve：搬运到期任务 →
 *    取 ready；成功 ZREM processing + HDEL index（ack）；
 *  - 处理器抛 {@see RetryException} → attempts > maxRetries 才 buried
 *    （与 beanstalkd 驱动的 releases > maxRetries 判定对称：maxRetries=N
 *    时总运行 N+2 次），否则 ZADD delayed（attempts+1、score = now +
 *    退避 delay）；
 *  - 未声明重试的处理失败 / 毒 payload → buried 保留现场（buries+1，
 *    需人工 kick 或按保留期 purge）；
 *  - stat → index 定位结构（delayed/processing/buried 走 ZSCORE O(1)，
 *    ready 走 LPOS O(N)——低频查询可接受），十字段映射 {@see TaskStat}
 *    （attempts → releases；processing 态映射 reserved；priority 恒为
 *    驱动默认 1024）.
 *
 * 能力位：delay ✓ / priority ✗ / tube ✓ / ttr ✓ / stat ✓ / onFinish ✗。
 * priority 为 ✗（评估矩阵结论）：redis 的 ready 是 FIFO LIST，按优先级
 * 消费需每优先级一个 list 或全量 ZSET 排序，代价高（Laravel 亦未支持）；
 * put 带 priority 显式抛 {@see exception\UnsupportedCapabilityException}
 * （fail-fast）.
 *
 * 连接：构造接受 `\Redis`（ext-redis）或 `\Predis\ClientInterface`
 * （predis）连接对象，两者命令签名兼容（EVAL 参数序差异在
 * {@see evalScript()} 内分派）。依赖策略与 pheanstalk / db 同款：
 * ext-redis / predis/predis 均为 suggest，未显式选 `TASK_DRIVER=redis`
 * 时零装配；显式选择但两者都缺失时装配期抛异常指引安装（
 * {@see RedisTaskConfiguration}）.
 *
 * @phpstan-type MemberMeta array{id: string, ttr: int, attempts: int, reserves: int, timeouts: int, buries: int, kicks: int, payload: string, member: string}
 */
final class RedisQueue extends AbstractQueue implements ConsumerInterface, QueueStatInterface
{
    public const DRIVER_NAME = 'redis';

    protected const TAG = '['.__CLASS__.'] ';

    /**
     * 键前缀默认值（多应用共用一个 redis 实例时用
     * env TASK_REDIS_PREFIX 区分各应用的键空间）.
     */
    public const DEFAULT_PREFIX = 'kuiper:task:';

    /**
     * 投递默认可见性超时秒数（PutOptions::ttr 为 null 时使用，与其他驱动同值）.
     */
    private const DEFAULT_TTR = 60;

    /**
     * stat 汇报的固定优先级（本驱动不支持投递优先级，全部任务此值，
     * 与其他驱动的默认优先级一致）.
     */
    private const DEFAULT_PRIORITY = 1024;

    /**
     * 每轮搬运 / 回收 / 清理脚本的批量上限（单脚本循环规模有界，
     * 大积压由消费轮询分多轮收敛）.
     */
    private const BATCH_LIMIT = 100;

    /**
     * Lua 侧 member 前缀解析失败时的 ttr 兜底（防御外部篡改的毒 member
     * 不崩溃；正常 member 由 put 写入固定格式）.
     */
    private const FALLBACK_TTR = 60;

    private const MEMBER_PATTERN = '^(%d+):(%d+):(%d+):(%d+):(%d+):(%d+):(%d+):(.*)$';

    private const LUA_PUT = <<<'LUA'
local id = redis.call('INCR', KEYS[1])
local member = tostring(id)..':'..ARGV[1]..':0:0:0:0:0:'..ARGV[4]
if tonumber(ARGV[2]) > 0 then
    redis.call('ZADD', KEYS[2], tonumber(ARGV[3]), member)
else
    redis.call('LPUSH', KEYS[3], member)
end
redis.call('HSET', KEYS[4], tostring(id), ARGV[5]..'\0'..member)
return tostring(id)
LUA;

    private const LUA_RESERVE = <<<'LUA'
local member = redis.call('RPOP', KEYS[1])
if not member then
    return false
end
local id, ttr, a, r, ti, b, k, p = string.match(member, ARGV[3])
if not id then
    -- 毒 member（前缀格式不符，外部篡改）：不重建不登记 index，按默认租约登记处理中（不丢不崩）
    redis.call('ZADD', KEYS[2], tonumber(ARGV[1]) + tonumber(ARGV[4]), member)
    return member
end
local m2 = id..':'..ttr..':'..a..':'..tostring(tonumber(r) + 1)..':'..ti..':'..b..':'..k..':'..p
redis.call('ZADD', KEYS[2], tonumber(ARGV[1]) + tonumber(ttr), m2)
redis.call('HSET', KEYS[3], id, ARGV[2]..'\0'..m2)
return m2
LUA;

    private const LUA_MOVE_DELAYED = <<<'LUA'
local due = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', tonumber(ARGV[1]), 'LIMIT', 0, tonumber(ARGV[2]))
local moved = 0
for i = 1, #due do
    if redis.call('ZREM', KEYS[1], due[i]) == 1 then
        redis.call('LPUSH', KEYS[2], due[i])
        moved = moved + 1
    end
end
return moved
LUA;

    private const LUA_RECLAIM = <<<'LUA'
local expired = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', tonumber(ARGV[1]), 'LIMIT', 0, tonumber(ARGV[2]))
local n = 0
for i = 1, #expired do
    if redis.call('ZREM', KEYS[1], expired[i]) == 1 then
        local id, ttr, a, r, ti, b, k, p = string.match(expired[i], ARGV[3])
        local m2 = expired[i]
        if id then
            m2 = id..':'..ttr..':'..a..':'..r..':'..tostring(tonumber(ti) + 1)..':'..b..':'..k..':'..p
            redis.call('HSET', KEYS[3], id, ARGV[4]..'\0'..m2)
        end
        redis.call('LPUSH', KEYS[2], m2)
        n = n + 1
    end
end
return n
LUA;

    private const LUA_ACK = <<<'LUA'
if redis.call('ZREM', KEYS[1], ARGV[1]) == 0 then
    return 0
end
redis.call('HDEL', KEYS[2], ARGV[2])
return 1
LUA;

    private const LUA_RETRY = <<<'LUA'
if redis.call('ZREM', KEYS[1], ARGV[1]) == 0 then
    return 0
end
redis.call('ZADD', KEYS[2], tonumber(ARGV[2]), ARGV[3])
redis.call('HSET', KEYS[3], ARGV[4], ARGV[5])
return 1
LUA;

    private const LUA_BURY = <<<'LUA'
if redis.call('ZREM', KEYS[1], ARGV[1]) == 0 then
    return 0
end
redis.call('ZADD', KEYS[2], tonumber(ARGV[2]), ARGV[3])
if ARGV[4] ~= '' then
    redis.call('HSET', KEYS[3], ARGV[4], ARGV[5])
end
return 1
LUA;

    /**
     * 租约丢失补偿：处理耗时 > ttr，任务已被 {@see LUA_RECLAIM} 从
     * processing 摘走（ready / 被他人重新 reserve），按 member 的失败处置
     * （LUA_RETRY / LUA_BURY）返回 0 会静默丢弃——不重投、不 buried、
     * attempts 不推进 → 毒任务无限重跑、maxRetries 永不触发。
     *
     * 本脚本按 id（index HASH）重新定位任务当前所在结构并覆盖写回目标
     * 结构，计数照常推进（对齐 db 驱动 requeue() 无条件 UPDATE 的语义）。
     *
     * KEYS: [1]=processing [2]=目标 ZSET(delayed/buried) [3]=index
     *       [4]=另一 ZSET(buried/delayed) [5]=ready LIST
     * ARGV: [1]=id [2]=score [3]=member 模式 [4]=tube [5]=推进的计数段
     *       （'attempts' 或 'buries'）
     *
     * 返回：1=已补偿；0=index 无此 id（任务已被 ack 消费 / 毒 member 无法
     * 定位）；-1=index 记录的 tube 与当前 tube 不一致（防御，不动数据）.
     */
    private const LUA_RELOCATE = <<<'LUA'
local entry = redis.call('HGET', KEYS[3], ARGV[1])
if not entry then
    return 0
end
local sep = string.find(entry, '\0', 1, true)
if not sep then
    return 0
end
if string.sub(entry, 1, sep - 1) ~= ARGV[4] then
    return -1
end
local member = string.sub(entry, sep + 1)
local id, ttr, a, r, ti, b, k, p = string.match(member, ARGV[3])
if not id then
    return 0
end
redis.call('ZREM', KEYS[1], member)
redis.call('ZREM', KEYS[2], member)
redis.call('ZREM', KEYS[4], member)
redis.call('LREM', KEYS[5], 0, member)
local m2
if ARGV[5] == 'attempts' then
    m2 = id..':'..ttr..':'..tostring(tonumber(a) + 1)..':'..r..':'..ti..':'..b..':'..k..':'..p
else
    m2 = id..':'..ttr..':'..a..':'..r..':'..ti..':'..tostring(tonumber(b) + 1)..':'..k..':'..p
end
redis.call('ZADD', KEYS[2], tonumber(ARGV[2]), m2)
redis.call('HSET', KEYS[3], ARGV[1], ARGV[4]..'\0'..m2)
return 1
LUA;

    private const LUA_KICK = <<<'LUA'
if redis.call('ZREM', KEYS[1], ARGV[1]) == 0 then
    return 0
end
redis.call('LPUSH', KEYS[2], ARGV[2])
redis.call('HSET', KEYS[3], ARGV[3], ARGV[4])
return 1
LUA;

    private const LUA_PURGE = <<<'LUA'
local expired = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', tonumber(ARGV[1]), 'LIMIT', 0, tonumber(ARGV[2]))
local n = 0
for i = 1, #expired do
    if redis.call('ZREM', KEYS[1], expired[i]) == 1 then
        local id = string.match(expired[i], '^(%d+):')
        if id then
            redis.call('HDEL', KEYS[2], id)
        end
        n = n + 1
    end
end
return n
LUA;

    private readonly \Closure $clock;

    /**
     * @param \Redis|ClientInterface $connection ext-redis 或 predis 连接
     * @param string                 $prefix     键前缀（多应用共用实例时区分键空间）
     * @param list<string>           $tubes      消费的 tube 列表（默认 default；
     *                                           投递侧 PutOptions::tube 的 'default'
     *                                           占位映射列表首项）
     * @param \Closure|null          $clock      时钟缝：delay / 租约 / 退避的时间源
     *                                           （测试注入固定时钟避免 sleep）
     */
    public function __construct(
        private readonly \Redis|ClientInterface $connection,
        private readonly string $prefix = self::DEFAULT_PREFIX,
        private readonly array $tubes = [PutOptions::DEFAULT_TUBE],
        ?\Closure $clock = null,
        private readonly ?TaskTelemetry $telemetry = null,
    ) {
        $this->setLogger(new NullLogger());
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function put(TaskInterface $task, ?PutOptions $options = null): TaskHandle
    {
        $options ??= new PutOptions();
        // 与其他驱动一致：投递前先解析处理器，找不到立即失败而不是进队列后静默丢弃
        $this->getProcessor($task);
        $this->assertPutOptions($options);

        // PutOptions::tube 的 'default' 是「未指定」占位：映射到驱动配置的
        // 默认 tube（tubes 列表首项）；显式指定的 tube 直接使用
        $tube = PutOptions::DEFAULT_TUBE !== $options->tube ? $options->tube : $this->tubes[0];
        $ttr = $options->ttr ?? self::DEFAULT_TTR;
        $now = ($this->clock)();
        // otel 投递端 span（未装配埋点时 null 零开销）：traceparent 注入
        // AbstractTask 槽位，serialize 随 member 跨进程携带
        [$publishSpan, $traceparent] = null !== $this->telemetry
            ? $this->telemetry->startPublish($tube, get_class($task))
            : [null, null];
        if ($task instanceof AbstractTask && null !== $traceparent) {
            $task->setTraceContext($traceparent);
        }
        try {
            /** @var string|false|null $id eval 返回 member 格式校验见脚本 */
            $id = $this->evalScript(self::LUA_PUT, [
                $this->prefix.'seq',
                $this->delayedKey($tube),
                $this->readyKey($tube),
                $this->indexKey(),
            ], [(string) $ttr, (string) $options->delay, (string) ($now + $options->delay), serialize($task), $tube]);
            if (!\is_string($id) || '' === $id) {
                throw new \RuntimeException('Failed to enqueue task to redis (put script returned no id)');
            }
        } catch (\Throwable $e) {
            $this->telemetry?->endPublish($publishSpan, $e);

            throw $e;
        }
        $this->telemetry?->endPublish($publishSpan, null);

        return new TaskHandle($id);
    }

    public function capabilities(): TaskCapabilities
    {
        // priority 为 ✗：ready 是 FIFO LIST，按优先级消费需每优先级一个 list
        // 或全量 ZSET 排序，代价高（Laravel 亦未支持）；onFinish 无结果回传通道
        return new TaskCapabilities(
            delay: true,
            priority: false,
            tube: true,
            ttr: true,
            stat: true,
            onFinish: false,
        );
    }

    public function consume(?callable $shouldStop = null): int
    {
        // 租约回收：崩溃消费者留下的超租约任务回滚（每轮顺带执行，
        // 多实例并发安全——回收脚本 ZREM 先到先得）
        $this->reclaimExpiredLeases();

        $processed = 0;
        while (null === $shouldStop || !$shouldStop()) {
            $reserved = $this->reserve();
            if (null === $reserved) {
                // 无可消费任务：返回控制权给 task-worker 的轮询循环
                // （投递→消费延迟 = TASK_POLL_INTERVAL + 延迟搬运轮询，
                // redis 驱动的固有轮询代价，与 db 驱动同款）
                break;
            }
            if ($this->processReserved($reserved['tube'], $reserved['member'])) {
                ++$processed;
            }
        }

        return $processed;
    }

    public function stat(TaskHandle $handle): ?TaskStat
    {
        $entry = $this->hGetOrNull($this->indexKey(), $handle->getId());
        if (null === $entry) {
            // 任务不存在：未投递过该 id / 已消费完成（ack 删除 index）
            return null;
        }
        $sep = strpos($entry, "\0");
        if (false === $sep) {
            return null;
        }
        $tube = substr($entry, 0, $sep);
        $member = substr($entry, $sep + 1);
        $parsed = self::parseMember($member);
        if (null === $parsed) {
            return null;
        }
        $state = $this->resolveState($parsed['member'], $tube);
        if (null === $state) {
            // index 残留但任务已不在任何结构（完成路径 ack 原子删除，
            // 正常不出现；防御式收敛为「已消费」）
            $this->hDel($this->indexKey(), $handle->getId());

            return null;
        }

        return new TaskStat(
            id: $handle->getId(),
            tube: $tube,
            state: $state,
            priority: self::DEFAULT_PRIORITY,
            ttr: $parsed['ttr'],
            releases: $parsed['attempts'],
            reserves: $parsed['reserves'],
            timeouts: $parsed['timeouts'],
            buries: $parsed['buries'],
            kicks: $parsed['kicks'],
        );
    }

    /**
     * 把 buried 任务人工踢回 ready（对照 beanstalkd kick：任务重新参与
     * 抢占，attempts 保留、kicks 计数 +1）.
     *
     * @return bool 任务存在且处于 buried 状态时 true
     */
    public function kick(TaskHandle $handle): bool
    {
        $parsed = $this->locateByHandle($handle);
        if (null === $parsed) {
            return false;
        }
        $newMember = self::rebuildMember($parsed, kicks: $parsed['kicks'] + 1);

        return 1 === $this->evalInt(self::LUA_KICK, [
            $this->buriedKey($parsed['tube']),
            $this->readyKey($parsed['tube']),
            $this->indexKey(),
        ], [
            $parsed['member'],
            $newMember,
            $handle->getId(),
            $parsed['tube']."\0".$newMember,
        ]);
    }

    /**
     * 清理过期的 buried 任务（毒任务/重试超限的保留策略），由运维侧
     * 周期执行（对照 db 驱动的 task-cleanup --buried-days；本驱动不注册
     * 清理命令，脚本示例见组件文档「redis 驱动」节）；不自动清理.
     *
     * @param int $olderThanDays 删除埋葬时刻早于 N 天前的 buried 任务
     *
     * @return int 清理数量
     */
    public function purgeBuried(int $olderThanDays): int
    {
        return $this->purgeBuriedTubes($this->tubes, $olderThanDays);
    }

    /**
     * 统计过期的 buried 任务数（保留期预览，对照 task-cleanup --dry-run）.
     */
    public function countBuried(int $olderThanDays): int
    {
        $cutoff = ($this->clock)() - $olderThanDays * 86400;
        $total = 0;
        foreach (array_unique($this->tubes) as $tube) {
            $count = $this->cmd('zCount', [$this->buriedKey($tube), '-inf', (string) $cutoff]);
            $total += \is_int($count) ? $count : 0;
        }

        return $total;
    }

    /**
     * 回收超租约的 processing 任务：租约到期（reserve 时刻 + ttr）视为
     * 消费端崩溃，回滚 ready 并计数 timeouts（下轮抢占重投）.
     *
     * 独立公开供运维与测试直接调用；{@see consume()} 每轮开头自动执行.
     *
     * @return int 回收任务数
     */
    public function reclaimExpiredLeases(): int
    {
        $now = ($this->clock)();
        $reclaimed = 0;
        foreach (array_unique($this->tubes) as $tube) {
            $reclaimed += $this->evalInt(self::LUA_RECLAIM, [
                $this->processingKey($tube),
                $this->readyKey($tube),
                $this->indexKey(),
            ], [
                (string) $now,
                (string) self::BATCH_LIMIT,
                self::MEMBER_PATTERN,
                $tube,
            ]);
        }

        return $reclaimed;
    }

    /**
     * 把 delayed ZSET 中到期的任务原子搬运到 ready（多实例并发安全：
     * ZREM 先到先得，同一任务只被一个实例搬运）.
     *
     * 独立公开供测试与并发验证直接调用；consume 循环内 reserve 前自动执行.
     *
     * @return int 搬运任务数
     */
    public function moveDelayed(): int
    {
        $now = ($this->clock)();
        $moved = 0;
        foreach (array_unique($this->tubes) as $tube) {
            $moved += $this->evalInt(self::LUA_MOVE_DELAYED, [
                $this->delayedKey($tube),
                $this->readyKey($tube),
            ], [(string) $now, (string) self::BATCH_LIMIT]);
        }

        return $moved;
    }

    protected function finishResult(TaskEvent $event, mixed $result): void
    {
        // redis 驱动无结果回传通道：结果只记录日志（对照 swoole 的 server->finish()）
        $this->logger?->debug(static::TAG.'task {taskId} finished', ['taskId' => $event->getTaskId(), 'result' => $result]);
    }

    /**
     * 从 ready 取一条任务（多 tube 依次尝试）：先搬运该 tube 的到期
     * delayed 任务，再执行 reserve 脚本（RPOP → 登记租约 → 更新 index，
     * 脚本内原子）.
     *
     * @return array{tube: string, member: string}|null 命中的任务；无任务时 null
     */
    private function reserve(): ?array
    {
        foreach (array_unique($this->tubes) as $tube) {
            $this->evalScript(self::LUA_MOVE_DELAYED, [
                $this->delayedKey($tube),
                $this->readyKey($tube),
            ], [(string) ($this->clock)(), (string) self::BATCH_LIMIT]);
            /** @var string|false|null $member */
            $member = $this->evalScript(self::LUA_RESERVE, [
                $this->readyKey($tube),
                $this->processingKey($tube),
                $this->indexKey(),
            ], [
                (string) ($this->clock)(),
                $tube,
                self::MEMBER_PATTERN,
                (string) self::FALLBACK_TTR,
            ]);
            if (\is_string($member) && '' !== $member) {
                return ['tube' => $tube, 'member' => $member];
            }
        }

        return null;
    }

    /**
     * 处置单条已 reserve 的任务：成功 ack（ZREM processing + HDEL index）；
     * RetryException 按 attempts 判断重投 delayed / bury；其他失败与毒
     * payload bury.
     *
     * @return bool 任务是否被成功处理（成功 ack 才计 true）
     */
    private function processReserved(string $tube, string $member): bool
    {
        $parsed = self::parseMember($member);
        $task = null === $parsed
            ? false
            : @unserialize($parsed['payload'], ['allowed_classes' => true]);
        if (!$task instanceof TaskInterface) {
            // 毒 payload：buried 保留现场（对照文件驱动的失败队列文件）
            $this->logger?->error(static::TAG.'failed to unserialize task {taskId}, buried', [
                'taskId' => null === $parsed ? $member : $parsed['id'],
            ]);
            $this->bury($tube, $member, $parsed);

            return false;
        }
        $event = new TaskEvent((int) $parsed['id'], 0, $task);
        // otel 消费端 span（未装配埋点时 null 零开销）：从任务 traceContext
        // 槽位提取投递端 traceparent，接续同一条跨进程 trace
        $traceparent = $task instanceof AbstractTask ? $task->getTraceContext() : null;
        $span = $this->telemetry?->startProcess($tube, get_class($task), $parsed['id'], $traceparent);
        $startedAt = microtime(true);
        try {
            $this->dispatchEvent($event);
            $this->ack($tube, $member, $parsed['id']);
            $this->telemetry?->endProcess($span, null, 'ok', microtime(true) - $startedAt, $tube);
            $this->dispatchConsumerEvent(new TaskProcessedEvent($task, self::DRIVER_NAME, $parsed['id']));

            return true;
        } catch (RetryException $e) {
            $attempts = $parsed['attempts'];
            // attempts > maxRetries 才 buried（与 beanstalkd 驱动的
            // releases > maxRetries 对称）：maxRetries=N 时总运行 N+2 次
            if ($attempts > $e->getMaxRetries()) {
                // 重试超限：buried（毒任务兜底），需人工 kick 或按保留期清理
                $this->logger?->error(static::TAG.'stop retrying task {taskId} after {attempts} attempt(s), buried: {message}', [
                    'taskId' => $parsed['id'],
                    'attempts' => $attempts + 1,
                    'message' => $e->getMessage(),
                ]);
                $this->bury($tube, $member, $parsed);
                $this->telemetry?->endProcess($span, $e, 'buried', microtime(true) - $startedAt, $tube);
                $this->dispatchConsumerEvent(new TaskFailedEvent($task, self::DRIVER_NAME, $parsed['id'], $e, TaskFailedEvent::DISPOSITION_BURIED));
            } else {
                $this->logger?->warning(static::TAG.'retry task {taskId} (attempt {attempt}/{max}, delay {delay}s)', [
                    'taskId' => $parsed['id'],
                    'attempt' => $attempts + 2,
                    'max' => $e->getMaxRetries() + 1,
                    'delay' => $e->getDelay(),
                ]);
                // 重投 delayed 退避重试：attempts+1、score = now + 退避 delay
                $this->retry($tube, $member, $parsed, $e->getDelay());
                $this->telemetry?->endProcess($span, $e, 'retried', microtime(true) - $startedAt, $tube);
                $this->dispatchConsumerEvent(new TaskFailedEvent($task, self::DRIVER_NAME, $parsed['id'], $e, TaskFailedEvent::DISPOSITION_RETRY));
            }

            return false;
        } catch (\Throwable $e) {
            // 未声明重试的处理失败：毒任务兜底，buried
            $this->logger?->error(static::TAG.'task {taskId} failed, buried: {message}', [
                'taskId' => $parsed['id'],
                'message' => $e->getMessage(),
                'exception' => get_class($e),
            ]);
            $this->bury($tube, $member, $parsed);
            $this->telemetry?->endProcess($span, $e, 'buried', microtime(true) - $startedAt, $tube);
            $this->dispatchConsumerEvent(new TaskFailedEvent($task, self::DRIVER_NAME, $parsed['id'], $e, TaskFailedEvent::DISPOSITION_BURIED));

            return false;
        }
    }

    /**
     * 处理成功：ZREM processing + HDEL index（Lua 原子）.
     */
    private function ack(string $tube, string $member, string $id): void
    {
        if (0 === $this->evalInt(self::LUA_ACK, [
            $this->processingKey($tube),
            $this->indexKey(),
        ], [$member, $id])) {
            // 任务超租约已被回收重投（ZREM 按值不匹配）：本次处理结果
            // 丢弃，任务会重新处理——at-least-once 语义，处理器需幂等
            // （与 beanstalkd / db 驱动的租约语义一致）
            $this->logger?->warning(static::TAG.'task {taskId} lease expired during processing, result discarded', ['taskId' => $id]);
        }
    }

    /**
     * RetryException 重投：ZREM processing → ZADD delayed（attempts+1，
     * score = now + 退避）→ HSET index（Lua 原子）.
     *
     * 租约已过期（任务被回收重投，processing 里没有这个 member → 脚本
     * 返回 0）时走按 id 定位的补偿路径：任务仍进 delayed 且 attempts 照常
     * 推进，否则毒任务会无限重跑、maxRetries 永不触发.
     *
     * @param MemberMeta $parsed {@see parseMember()} 结果
     */
    private function retry(string $tube, string $member, array $parsed, int $delay): void
    {
        $newMember = self::rebuildMember($parsed, attempts: $parsed['attempts'] + 1);
        $score = (string) (($this->clock)() + $delay);
        if (1 === $this->evalInt(self::LUA_RETRY, [
            $this->processingKey($tube),
            $this->delayedKey($tube),
            $this->indexKey(),
        ], [
            $member,
            $score,
            $newMember,
            $parsed['id'],
            $tube."\0".$newMember,
        ])) {
            return;
        }

        $this->relocateLostLease($tube, $parsed['id'], $member, $this->delayedKey($tube), $this->buriedKey($tube), $score, 'attempts', 'retry');
    }

    /**
     * 毒任务兜底：ZREM processing → ZADD buried（score = 埋葬时刻，
     * 保留期清理依据）→ HSET index（buries+1，Lua 原子）.
     *
     * 租约已过期时同样走按 id 定位的补偿路径（buries 照常推进），不静默丢弃.
     *
     * @param MemberMeta|null $parsed member 解析结果；毒 member
     *                                （格式不符）时原样埋葬不推进计数
     */
    private function bury(string $tube, string $member, ?array $parsed): void
    {
        $id = null === $parsed ? '' : $parsed['id'];
        $newMember = null === $parsed
            ? $member
            : self::rebuildMember($parsed, buries: $parsed['buries'] + 1);
        $score = (string) ($this->clock)();
        if (1 === $this->evalInt(self::LUA_BURY, [
            $this->processingKey($tube),
            $this->buriedKey($tube),
            $this->indexKey(),
        ], [
            $member,
            $score,
            $newMember,
            $id,
            $tube."\0".$newMember,
        ])) {
            return;
        }

        $this->relocateLostLease($tube, $id, $member, $this->buriedKey($tube), $this->delayedKey($tube), $score, 'buries', 'bury');
    }

    /**
     * 租约丢失补偿：按 id 从 index 定位任务当前所在结构，覆盖写回目标
     * 结构并推进计数（{@see LUA_RELOCATE}）.
     *
     * 任务已彻底消失（被其他消费者 ack，index 无此 id）或毒 member 无 id
     * 可定位时无法补偿——至少记 error 日志，不静默丢弃.
     */
    private function relocateLostLease(string $tube, string $id, string $member, string $targetKey, string $otherKey, string $score, string $counter, string $action): void
    {
        if ('' === $id) {
            $this->logger?->error(static::TAG.'{action} disposition discarded for unparsable member {member}: lease expired and member has no id to relocate by', [
                'action' => $action,
                'member' => $member,
            ]);

            return;
        }
        $relocated = $this->evalInt(self::LUA_RELOCATE, [
            $this->processingKey($tube),
            $targetKey,
            $this->indexKey(),
            $otherKey,
            $this->readyKey($tube),
        ], [$id, $score, self::MEMBER_PATTERN, $tube, $counter]);
        if (1 === $relocated) {
            $this->logger?->warning(static::TAG.'task {taskId} lease expired during processing, {action} applied by id ({counter} advanced): task relocated to {tube}', [
                'taskId' => $id,
                'action' => $action,
                'counter' => $counter,
                'tube' => $tube,
            ]);

            return;
        }
        $this->logger?->error(static::TAG.'{action} disposition discarded for task {taskId}: lease expired and task can no longer be located by id ({reason})', [
            'taskId' => $id,
            'action' => $action,
            'reason' => -1 === $relocated ? 'index tube mismatch' : 'task gone from index',
        ]);
    }

    /**
     * stat / kick 的 id 定位：读 index 拆 tube + member，解析计数；任务
     * 不存在（未投递 / 已消费完成）或协议损坏时返回 null.
     *
     * @return array{id: string, ttr: int, attempts: int, reserves: int, timeouts: int, buries: int, kicks: int, payload: string, member: string, tube: string}|null
     */
    private function locateByHandle(TaskHandle $handle): ?array
    {
        $entry = $this->hGetOrNull($this->indexKey(), $handle->getId());
        if (null === $entry) {
            return null;
        }
        $sep = strpos($entry, "\0");
        if (false === $sep) {
            return null;
        }
        $parsed = self::parseMember(substr($entry, $sep + 1));
        if (null === $parsed) {
            return null;
        }

        return [...$parsed, 'tube' => substr($entry, 0, $sep)];
    }

    /**
     * 任务当前所处结构 → TaskStat 状态名（beanstalkd 状态词汇：
     * processing 结构映射 reserved；ready 用 LPOS 定位）.
     */
    private function resolveState(string $member, string $tube): ?string
    {
        if (null !== $this->zScoreOrNull($this->processingKey($tube), $member)) {
            return 'reserved';
        }
        if (null !== $this->zScoreOrNull($this->delayedKey($tube), $member)) {
            return 'delayed';
        }
        if (null !== $this->zScoreOrNull($this->buriedKey($tube), $member)) {
            return 'buried';
        }
        if ($this->lPos($this->readyKey($tube), $member) >= 0) {
            return 'ready';
        }

        return null;
    }

    /**
     * purge 本驱动 tubes 的过期 buried 任务.
     *
     * @param list<string> $tubes
     */
    private function purgeBuriedTubes(array $tubes, int $olderThanDays): int
    {
        $cutoff = ($this->clock)() - $olderThanDays * 86400;
        $purged = 0;
        foreach (array_unique($tubes) as $tube) {
            $purged += $this->evalInt(self::LUA_PURGE, [
                $this->buriedKey($tube),
                $this->indexKey(),
            ], [(string) $cutoff, (string) self::BATCH_LIMIT]);
        }

        return $purged;
    }

    /**
     * member 解析（PHP 侧）：前 7 段十进制元数据 + 第 8 段 payload
     * （serialize 输出以类型字母开头，explode limit 8 保证 payload
     * 段二进制完整）；格式不符返回 null（毒 member 防御）.
     *
     * @return MemberMeta|null
     */
    private static function parseMember(string $member): ?array
    {
        $parts = explode(':', $member, 8);
        if (\count($parts) < 8) {
            return null;
        }
        /** @var list<string> $nums 前 7 段 */
        $nums = \array_slice($parts, 0, 7);
        foreach ($nums as $num) {
            if (!ctype_digit($num)) {
                return null;
            }
        }

        return [
            'id' => $nums[0],
            'ttr' => (int) $nums[1],
            'attempts' => (int) $nums[2],
            'reserves' => (int) $nums[3],
            'timeouts' => (int) $nums[4],
            'buries' => (int) $nums[5],
            'kicks' => (int) $nums[6],
            'payload' => $parts[7],
            'member' => $member,
        ];
    }

    /**
     * 元数据推进后的新 member（任务全局唯一标识不变，只有计数前缀变化）.
     *
     * @param MemberMeta $parsed {@see parseMember()} 结果
     */
    private static function rebuildMember(array $parsed, ?int $attempts = null, ?int $reserves = null, ?int $timeouts = null, ?int $buries = null, ?int $kicks = null): string
    {
        return implode(':', [
            $parsed['id'],
            (string) $parsed['ttr'],
            (string) ($attempts ?? $parsed['attempts']),
            (string) ($reserves ?? $parsed['reserves']),
            (string) ($timeouts ?? $parsed['timeouts']),
            (string) ($buries ?? $parsed['buries']),
            (string) ($kicks ?? $parsed['kicks']),
            $parsed['payload'],
        ]);
    }

    /**
     * Lua 脚本返回的整数归一化（\Redis 数字 bulk 返回 int、predis 返回
     * int/string；非数值视为 0——脚本只返回计数或 member，计数路径专用）.
     *
     * @param list<string> $keys
     * @param list<string> $args
     */
    private function evalInt(string $script, array $keys, array $args): int
    {
        $result = $this->evalScript($script, $keys, $args);
        if (\is_int($result)) {
            return $result;
        }
        if (\is_numeric($result)) {
            return (int) $result;
        }

        return 0;
    }

    /**
     * 执行 Lua 脚本：ext-redis 与 predis 的 EVAL 参数序不同（前者
     * `eval(script, args, numKeys)`、后者 `eval(script, numKeys, ...args)`），
     * 在此统一分派.
     *
     * @param list<string> $keys
     * @param list<string> $args
     *
     * @return mixed 脚本返回值（\Redis nil bulk 为 false、predis 为 null，
     *               调用方以 {@see hGetOrNull()} / is_string 等归一化）
     */
    private function evalScript(string $script, array $keys, array $args): mixed
    {
        if ($this->connection instanceof \Redis) {
            return $this->connection->eval($script, array_merge($keys, $args), \count($keys));
        }

        // predis 的 EVAL 参数序：script, numkeys, keys..., args...
        return $this->connection->eval($script, \count($keys), ...array_merge($keys, $args));
    }

    /**
     * 普通命令分派：两种连接的同形调用（参数序一致，redis 命令协议
     * 即参数序）；方法名动态传递——predis 的 ClientInterface 无具体
     * 命令方法（走 __call），phpstan 不做方法名静态检查，返回值由
     * 各归一化辅助做真实类型窄化.
     *
     * @param list<string> $args
     */
    private function cmd(string $method, array $args): mixed
    {
        $connection = $this->connection;

        return $connection->{$method}(...$args);
    }

    /**
     * HGET 归一化：成员不存在时 \Redis 返回 false、predis 返回 null.
     */
    private function hGetOrNull(string $key, string $field): ?string
    {
        $value = $this->cmd('hGet', [$key, $field]);

        return \is_string($value) && '' !== $value ? $value : null;
    }

    private function hDel(string $key, string $field): void
    {
        $this->cmd('hDel', [$key, $field]);
    }

    /**
     * ZSCORE 归一化：成员不存在时 \Redis 返回 false、predis 返回 null，
     * 存在时为数值（float 或 int 表示形式）.
     */
    private function zScoreOrNull(string $key, string $member): ?string
    {
        $score = $this->cmd('zScore', [$key, $member]);

        return \is_scalar($score) && false !== $score ? (string) $score : null;
    }

    /**
     * LPOS（redis-server >= 6.2）：ready LIST 内成员位置；不存在返回 -1，
     * 服务器过旧不支持该命令时抛异常由调用方传播（stat 是低频查询，
     * 版本要求见组件文档「redis 驱动」节）.
     */
    private function lPos(string $key, string $member): int
    {
        $index = $this->cmd('lPos', [$key, $member]);

        return \is_int($index) ? $index : -1;
    }

    private function readyKey(string $tube): string
    {
        return $this->prefix.'ready:'.$tube;
    }

    private function delayedKey(string $tube): string
    {
        return $this->prefix.'delayed:'.$tube;
    }

    private function processingKey(string $tube): string
    {
        return $this->prefix.'processing:'.$tube;
    }

    private function buriedKey(string $tube): string
    {
        return $this->prefix.'buried:'.$tube;
    }

    private function indexKey(): string
    {
        return $this->prefix.'index';
    }
}
