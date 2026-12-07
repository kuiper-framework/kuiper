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

namespace kuiper\task\db;

use kuiper\db\ConnectionInterface;
use kuiper\db\constants\ErrorCode;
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
use Psr\Log\NullLogger;

/**
 * 任务队列（db 驱动，MySQL 8）：任务落应用自有数据库表.
 *
 * 表结构（kuiper_task，安装时手工建表——框架不自动建表，DDL 见组件
 * 文档「db 驱动」节）：一行一个任务，payload 为 serialize(TaskInterface)
 * 强类型 DTO（与 file/beanstalkd 同源）；tube / priority / available_at /
 * reserved_at + ttr / attempts / state 列分别承载投递选项与生命周期状态.
 *
 * 语义映射：
 *  - put → INSERT（available_at = now + delay，返回自增 id 作为
 *    {@see TaskHandle}）；
 *  - consume → 短事务抢占：`SELECT ... WHERE state='ready' AND
 *    available_at<=now ORDER BY priority,id LIMIT 1 FOR UPDATE SKIP LOCKED`
 *    锁行后 UPDATE 为 reserved（reserved_at=now、reserves+1）再提交——
 *    SKIP LOCKED 让并发消费者跳过对方锁住的行，同一任务不会被两个
 *    实例同时取走（MySQL 8 官方推荐的队列抢占模式）；
 *  - 成功 → DELETE 行（无需 done 状态，保留策略只针对 buried）；
 *  - 处理器抛 {@see RetryException} → attempts > maxRetries 才 buried
 *    （与 beanstalkd 驱动的 releases > maxRetries 判定对称：maxRetries=N
 *    时总运行 N+2 次），否则写回 ready（attempts+1、available_at =
 *    now + 退避 delay，对照 beanstalkd 的 release / bury）；
 *  - 未声明重试的处理失败 / 毒 payload → buried 保留现场（buries+1，
 *    需人工排查后 kick 或由 task-cleanup 清理）；
 *  - 租约回收：reserved 且 reserved_at + ttr 到期的行回滚 ready
 *    （timeouts+1），每轮 consume 开头顺带执行（多实例并发回收由
 *    UPDATE 行锁天然串行化，同一行只回收一次）；
 *  - stat → 行记录天然支持，十字段映射 {@see TaskStat}（retries 计数
 *    映射 releases；state='ready' 且 available_at 未到期映射 delayed）.
 *
 * 消费范围：只消费配置的 tubes（默认 `default`，env `TASK_DB_TUBES`
 * 逗号分隔扩展）——与 beanstalkd 驱动的 watch 语义同构：put 显式指定
 * tube 的任务由配置了相同 tube 的消费者处理.
 *
 * 依赖：kuiper/db（suggest）——env `TASK_DRIVER=db` 显式选择时由
 * {@see DbTaskConfiguration} 装配期检查并指引安装；连接复用 db 包的
 * {@see ConnectionInterface} bean（本类经 getPdo() 使用底层句柄，
 * 不引入新的连接管理）.
 */
final class DbQueue extends AbstractQueue implements ConsumerInterface, QueueStatInterface
{
    public const DRIVER_NAME = 'db';

    protected const TAG = '['.__CLASS__.'] ';

    /**
     * 默认队列表名（多应用共用一个库时可用配置覆盖）.
     */
    public const DEFAULT_TABLE = 'kuiper_task';

    /**
     * 投递默认优先级（beanstalkd 惯例，与其他驱动同值）.
     */
    private const DEFAULT_PRIORITY = 1024;

    /**
     * 投递默认可见性超时秒数（PutOptions::ttr 为 null 时使用）.
     */
    private const DEFAULT_TTR = 60;

    private readonly \Closure $clock;

    /**
     * @param list<string>  $tubes 消费的 tube 列表（默认 default；
     *                             投递侧 PutOptions::tube 的 'default'
     *                             占位映射列表首项）
     * @param \Closure|null $clock 时钟缝：available_at / 租约 / 退避的
     *                             时间源（测试注入固定时钟避免 sleep）
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly string $table = self::DEFAULT_TABLE,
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
        $now = ($this->clock)();
        // otel 投递端 span（未装配埋点时 null 零开销）：traceparent 注入
        // AbstractTask 槽位，serialize 随任务对象落库跨进程携带
        [$publishSpan, $traceparent] = null !== $this->telemetry
            ? $this->telemetry->startPublish($tube, get_class($task))
            : [null, null];
        if ($task instanceof AbstractTask && null !== $traceparent) {
            $task->setTraceContext($traceparent);
        }
        try {
            $affected = $this->execute(
                'INSERT INTO '.$this->quotedTable().' (tube, payload, priority, state, available_at, reserved_at, ttr, attempts, reserves, timeouts, buries, kicks, created_at, updated_at)'
                ." VALUES (?, ?, ?, 'ready', ?, NULL, ?, 0, 0, 0, 0, 0, ?, ?)",
                [
                    $tube,
                    serialize($task),
                    $options->priority ?? self::DEFAULT_PRIORITY,
                    $options->delay > 0 ? $now + $options->delay : $now,
                    $options->ttr ?? self::DEFAULT_TTR,
                    $now,
                    $now,
                ]
            );
            if (1 !== $affected) {
                throw new \RuntimeException('Failed to insert task into '.$this->table);
            }
            $id = $this->getPdo()->lastInsertId();
            if (false === $id || '' === $id) {
                throw new \RuntimeException('Failed to read last insert id from '.$this->table);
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
        // delay/priority/tube/ttr/stat 全部字段化支持；onFinish 无结果回传通道
        return new TaskCapabilities(
            delay: true,
            priority: true,
            tube: true,
            ttr: true,
            stat: true,
            onFinish: false,
        );
    }

    public function consume(?callable $shouldStop = null): int
    {
        // 租约回收：崩溃消费者留下的 reserved 行到期回滚（每轮顺带执行，
        // 多实例并发安全——回收 UPDATE 的行锁天然串行化）
        $this->reclaimExpiredLeases();

        $processed = 0;
        while (null === $shouldStop || !$shouldStop()) {
            $reserved = $this->reserve();
            if (null === $reserved) {
                // 无可抢占任务：返回控制权给 task-worker 的轮询循环
                // （投递→消费延迟 = TASK_POLL_INTERVAL，db 驱动的固有轮询代价）
                break;
            }
            if ($this->processReserved($reserved)) {
                ++$processed;
            }
        }

        return $processed;
    }

    public function stat(TaskHandle $handle): ?TaskStat
    {
        $row = $this->fetchById((int) $handle->getId());
        if (null === $row) {
            // 任务已不存在（消费完成被删除 / 被 task-cleanup 清理）
            return null;
        }

        return new TaskStat(
            id: $handle->getId(),
            tube: self::toStr($row['tube']),
            state: $this->statState($row),
            priority: self::toInt($row['priority']),
            ttr: self::toInt($row['ttr']),
            releases: self::toInt($row['attempts']),
            reserves: self::toInt($row['reserves']),
            timeouts: self::toInt($row['timeouts']),
            buries: self::toInt($row['buries']),
            kicks: self::toInt($row['kicks']),
        );
    }

    /**
     * 回收租约到期的 reserved 行：reserved_at + ttr 过期视为消费端
     * 崩溃，回滚 ready 并计数 timeouts（下轮抢占重投）.
     *
     * 独立公开供运维与测试直接调用；{@see consume()} 每轮开头自动执行.
     *
     * @return int 回收行数
     */
    public function reclaimExpiredLeases(): int
    {
        return $this->execute(
            'UPDATE '.$this->quotedTable()." SET state = 'ready', reserved_at = NULL, timeouts = timeouts + 1, updated_at = ?"
            .' WHERE state = ? AND reserved_at + ttr <= ?',
            [($this->clock)(), self::STATE_RESERVED, ($this->clock)()]
        );
    }

    /**
     * 清理过期的 buried 任务（毒任务/重试超限的保留策略）.
     *
     * 由 task-cleanup 命令调用（建议运维侧 cron 周期执行）；不自动清理.
     *
     * @param int $olderThanDays 删除 updated_at 早于 N 天前的 buried 行
     *
     * @return int 删除行数
     */
    public function purgeBuried(int $olderThanDays): int
    {
        return $this->execute(
            'DELETE FROM '.$this->quotedTable().' WHERE state = ? AND updated_at <= ?',
            [self::STATE_BURIED, ($this->clock)() - $olderThanDays * 86400]
        );
    }

    /**
     * 统计过期的 buried 任务数（task-cleanup --dry-run 预览用）.
     */
    public function countBuried(int $olderThanDays): int
    {
        return $this->withReconnect(function (\PDO $pdo) use ($olderThanDays): int {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM '.$this->quotedTable().' WHERE state = ? AND updated_at <= ?');
            $stmt->execute([self::STATE_BURIED, ($this->clock)() - $olderThanDays * 86400]);
            $count = $stmt->fetchColumn();
            $stmt->closeCursor();
            \assert(false !== $count);

            return (int) $count;
        });
    }

    /**
     * 把 buried 任务人工踢回 ready（对照 beanstalkd kick：kick 后任务
     * 重新参与抢占，attempts 保留、available_at 重置为当前时刻）.
     *
     * @return bool 任务存在且处于 buried 状态时 true
     */
    public function kick(TaskHandle $handle): bool
    {
        return 1 === $this->execute(
            'UPDATE '.$this->quotedTable().' SET state = ?, available_at = ?, reserved_at = NULL, kicks = kicks + 1, updated_at = ? WHERE id = ? AND state = ?',
            [self::STATE_READY, ($this->clock)(), ($this->clock)(), (int) $handle->getId(), self::STATE_BURIED]
        );
    }

    protected function finishResult(TaskEvent $event, mixed $result): void
    {
        // db 驱动无结果回传通道：结果只记录日志（对照 swoole 的 server->finish()）
        $this->logger?->debug(static::TAG.'task {taskId} finished', ['taskId' => $event->getTaskId(), 'result' => $result]);
    }

    /**
     * 生命周期状态列.
     */
    private const STATE_READY = 'ready';

    private const STATE_RESERVED = 'reserved';

    private const STATE_BURIED = 'buried';

    /**
     * 抢占保留列：payload + stat 映射与处置所需字段.
     */
    private const RESERVED_COLUMNS = 'id, tube, payload, priority, ttr, attempts';

    /**
     * 短事务抢占一条 ready 任务：SELECT ... FOR UPDATE SKIP LOCKED 锁行
     * （跳过其他消费者锁住的行）→ UPDATE 为 reserved → 提交.
     *
     * 并发安全论证：两个消费者同时抢占时，先提交者持行锁把行改为
     * reserved；后进事务的 SELECT 走最新提交版本且 SKIP LOCKED 直接
     * 跳过被锁行——同一任务绝不会被两个实例同时取走；无任务时提交
     * 空事务返回 null（锁范围仅 LIMIT 1 命中的行，开销极小）.
     *
     * @return array<string, mixed>|null 命中的任务行；无任务时 null
     */
    private function reserve(): ?array
    {
        return $this->withReconnect(function (\PDO $pdo): ?array {
            $now = ($this->clock)();
            $pdo->beginTransaction();
            try {
                $placeholders = implode(', ', array_fill(0, \count($this->tubes), '?'));
                $stmt = $pdo->prepare(
                    'SELECT '.self::RESERVED_COLUMNS.' FROM '.$this->quotedTable()
                    .' WHERE state = ? AND available_at <= ? AND tube IN ('.$placeholders.')'
                    .' ORDER BY priority, id LIMIT 1 FOR UPDATE SKIP LOCKED'
                );
                $stmt->execute([self::STATE_READY, $now, ...$this->tubes]);
                $row = $stmt->fetch(\PDO::FETCH_ASSOC);
                $stmt->closeCursor();
                if (false === $row) {
                    $pdo->commit();

                    return null;
                }
                $stmt = $pdo->prepare(
                    'UPDATE '.$this->quotedTable().' SET state = ?, reserved_at = ?, reserves = reserves + 1, updated_at = ? WHERE id = ?'
                );
                $stmt->execute([self::STATE_RESERVED, $now, $now, $row['id']]);
                $pdo->commit();
            } catch (\Throwable $e) {
                // 断连时事务已随连接消亡（服务端回滚），死句柄上 rollBack
                // 会抛新异常掩盖断连原异常——只在非断连失败时回滚
                if (!ErrorCode::isDisconnectError($e)) {
                    $pdo->rollBack();
                }

                throw $e;
            }

            return $row;
        });
    }

    /**
     * 处置单条已抢占任务：成功 DELETE；RetryException 按 attempts 判断
     * 写回 / bury；其他失败与毒 payload bury.
     *
     * @param array<string, mixed> $row reserve() 返回的行
     *
     * @return bool 任务是否被成功处理（成功 DELETE 才计 true）
     */
    private function processReserved(array $row): bool
    {
        $taskId = self::toInt($row['id']);
        $task = @unserialize(self::toStr($row['payload']), ['allowed_classes' => true]);
        if (!$task instanceof TaskInterface) {
            // 毒 payload：buried 保留现场（行仍在表中，payload 原样可排查）
            $this->logger?->error(static::TAG.'failed to unserialize task {taskId}, buried', ['taskId' => $taskId]);
            $this->bury($taskId);

            return false;
        }
        $event = new TaskEvent($taskId, 0, $task);
        // otel 消费端 span（未装配埋点时 null 零开销）：从任务 traceContext
        // 槽位提取投递端 traceparent，接续同一条跨进程 trace
        $traceparent = $task instanceof AbstractTask ? $task->getTraceContext() : null;
        $destination = self::toStr($row['tube']);
        $span = $this->telemetry?->startProcess($destination, get_class($task), (string) $taskId, $traceparent);
        $startedAt = microtime(true);
        try {
            $this->dispatchEvent($event);
            $this->deleteById($taskId);
            $this->telemetry?->endProcess($span, null, 'ok', microtime(true) - $startedAt, $destination);
            $this->dispatchConsumerEvent(new TaskProcessedEvent($task, self::DRIVER_NAME, (string) $taskId));

            return true;
        } catch (RetryException $e) {
            $attempts = self::toInt($row['attempts']);
            // attempts > maxRetries 才 buried（与 beanstalkd 驱动的
            // releases > maxRetries 对称）：maxRetries=N 时总运行 N+2 次
            if ($attempts > $e->getMaxRetries()) {
                // 重试超限：buried（毒任务兜底），需人工 kick 或 task-cleanup 清理
                $this->logger?->error(static::TAG.'stop retrying task {taskId} after {attempts} attempt(s), buried: {message}', [
                    'taskId' => $taskId,
                    'attempts' => $attempts + 1,
                    'message' => $e->getMessage(),
                ]);
                $this->bury($taskId);
                $this->telemetry?->endProcess($span, $e, 'buried', microtime(true) - $startedAt, $destination);
                $this->dispatchConsumerEvent(new TaskFailedEvent($task, self::DRIVER_NAME, (string) $taskId, $e, TaskFailedEvent::DISPOSITION_BURIED));
            } else {
                $this->logger?->warning(static::TAG.'retry task {taskId} (attempt {attempt}/{max}, delay {delay}s)', [
                    'taskId' => $taskId,
                    'attempt' => $attempts + 2,
                    'max' => $e->getMaxRetries() + 1,
                    'delay' => $e->getDelay(),
                ]);
                // 写回 ready 退避重投：attempts+1、available_at = now + 退避 delay
                // （优先级保持不变，对照 beanstalkd release 保持原 priority）
                $this->requeue($taskId, $attempts + 1, $e->getDelay());
                $this->telemetry?->endProcess($span, $e, 'retried', microtime(true) - $startedAt, $destination);
                $this->dispatchConsumerEvent(new TaskFailedEvent($task, self::DRIVER_NAME, (string) $taskId, $e, TaskFailedEvent::DISPOSITION_RETRY));
            }

            return false;
        } catch (\Throwable $e) {
            // 未声明重试的处理失败：毒任务兜底，buried
            $this->logger?->error(static::TAG.'task {taskId} failed, buried: {message}', [
                'taskId' => $taskId,
                'message' => $e->getMessage(),
                'exception' => get_class($e),
            ]);
            $this->bury($taskId);
            $this->telemetry?->endProcess($span, $e, 'buried', microtime(true) - $startedAt, $destination);
            $this->dispatchConsumerEvent(new TaskFailedEvent($task, self::DRIVER_NAME, (string) $taskId, $e, TaskFailedEvent::DISPOSITION_BURIED));

            return false;
        }
    }

    /**
     * RetryException 退避重投：状态回 ready、attempts 计数推进、
     * available_at 推进退避窗口.
     */
    private function requeue(int $taskId, int $attempts, int $delay): void
    {
        $this->execute(
            'UPDATE '.$this->quotedTable().' SET state = ?, attempts = ?, available_at = ?, reserved_at = NULL, updated_at = ? WHERE id = ?',
            [self::STATE_READY, $attempts, ($this->clock)() + $delay, ($this->clock)(), $taskId]
        );
    }

    /**
     * 毒任务兜底：buried + buries 计数（保留行现场，等 kick 或清理）.
     */
    private function bury(int $taskId): void
    {
        $this->execute(
            'UPDATE '.$this->quotedTable().' SET state = ?, reserved_at = NULL, buries = buries + 1, updated_at = ? WHERE id = ?',
            [self::STATE_BURIED, ($this->clock)(), $taskId]
        );
    }

    private function deleteById(int $taskId): void
    {
        $this->execute('DELETE FROM '.$this->quotedTable().' WHERE id = ?', [$taskId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchById(int $taskId): ?array
    {
        return $this->withReconnect(function (\PDO $pdo) use ($taskId): ?array {
            $stmt = $pdo->prepare('SELECT * FROM '.$this->quotedTable().' WHERE id = ?');
            $stmt->execute([$taskId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return false === $row ? null : $row;
        });
    }

    /**
     * stat 状态映射：ready + 未到期 → delayed（beanstalkd 状态集），
     * 其余同名列直读.
     *
     * @param array<string, mixed> $row
     */
    private function statState(array $row): string
    {
        $state = self::toStr($row['state']);
        if (self::STATE_READY === $state && self::toInt($row['available_at']) > ($this->clock)()) {
            return 'delayed';
        }

        return $state;
    }

    /**
     * 行值窄化：PDO 行数组值类型为 mixed，列类型由 DDL 保证（int 列
     * 读回 int|string 视驱动而定）.
     */
    private static function toInt(mixed $value): int
    {
        \assert(\is_numeric($value));

        return (int) $value;
    }

    private static function toStr(mixed $value): string
    {
        \assert(\is_string($value));

        return $value;
    }

    /**
     * 惰性取底层 PDO 句柄（ConnectionInterface 是惰性连接包装，首次
     * getPdo() 才真正建立连接——装配不连库）.
     *
     * 不缓存裸 \PDO：容器 bean 持有的是 Connection 实例（稳定不变），
     * 其内部句柄可能被断连重建替换——每次现取才能拿到新句柄（缓存死
     * 句柄是「断连后永久失败」的根源之一）.
     */
    private function getPdo(): \PDO
    {
        return $this->connection->getPdo();
    }

    /**
     * 断连感知执行：断连类错误（PDOException 2006/2013 或 mysqlnd 告警
     * 被应用全局 error handler 升级成的 ErrorException「Packets out of
     * order」等）时重建连接并重试一次，重试仍失败才抛.
     *
     * 重建落在 db 包装层：disconnect() + connectToDatabase() 替换容器
     * bean（Connection 实例）内部持有的 PDO 句柄，bean 本身不变——
     * 不绕过容器、不在 task 层新建连接；重试经 getPdo() 现取新句柄.
     *
     * 只捕获连接层异常（\PDOException / \ErrorException，与 db 包
     * Connection::exec() 口径一致）：业务异常一律原样抛出，不重连、
     * 不重试——put() 的 INSERT 非幂等，对业务失败重试会产生重复任务。
     *
     * @template T
     *
     * @param \Closure(\PDO): T $fn
     *
     * @return T
     */
    private function withReconnect(\Closure $fn): mixed
    {
        try {
            return $fn($this->getPdo());
        } catch (\PDOException|\ErrorException $e) {
            if (!ErrorCode::isDisconnectError($e)) {
                throw $e;
            }
        }

        $this->logger?->notice(static::TAG.'db connection lost, reconnecting: {message}', ['message' => $e->getMessage()]);
        $this->connection->disconnect();
        $this->connection->connectToDatabase();

        return $fn($this->getPdo());
    }

    /**
     * 表名反引号包裹（表名来自配置，防保留字冲突；内部无注入面——
     * 值参数全部走 prepared statement）.
     */
    private function quotedTable(): string
    {
        return '`'.str_replace('`', '', $this->table).'`';
    }

    /**
     * 执行语句并返回受影响行数（失败抛 PDOException 由调用方传播——
     * put 端抛给应用、consume 端中断 task-worker 由容器重启接管，
     * 与 beanstalkd 驱动的连接异常语义一致；断连类错误由
     * {@see withReconnect()} 重建连接重试一次）.
     *
     * @param list<mixed> $params
     */
    private function execute(string $sql, array $params): int
    {
        return $this->withReconnect(static fn (\PDO $pdo): int => self::doExecute($pdo, $sql, $params));
    }

    /**
     * @param list<mixed> $params
     */
    private static function doExecute(\PDO $pdo, string $sql, array $params): int
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount();
    }
}
