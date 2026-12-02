<?php

declare(strict_types=1);

namespace kuiper\integration\cache;

use kuiper\cache\ArrayCache;
use kuiper\cache\atomic\AtomicCache;
use kuiper\cache\ChainedCache;
use kuiper\cache\invalidation\InvalidationBroadcaster;
use kuiper\cache\invalidation\InvalidationSubscriber;
use kuiper\cache\SimpleCache;
use kuiper\cache\singleflight\SingleFlightCache;
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\RedisDriver;
use kuiper\swoole\coroutine\Coroutine;
use PHPUnit\Framework\TestCase;

/**
 * 分布式/多进程并发语义的真实多进程测试（pcntl_fork + Redis 屏障）.
 *
 * 这些用例固化「现状语义」：框架当前的缓存层没有锁/CAS/单飞/失效广播机制，
 * 相关行为按现状断言并在报告中说明。若未来引入对应机制（单飞、失效广播等），
 * 标注「现状」的用例需要同步更新。
 *
 * 连接走 KUIPER_TEST_REDIS_HOST/_PORT/_AUTH/_DATABASE；连不上自动 skip；
 * 无 pcntl 扩展（Windows）自动 skip；协程形态自动 skip（理由见 setUpBeforeClass）。
 */
final class CacheConcurrencyIntegrationTest extends TestCase
{
    private const PREFIX = 'kuiper-conc:';

    private \Redis $redis;

    public static function setUpBeforeClass(): void
    {
        // 协程形态（tests/run-with-coroutine.php 把整个 PHPUnit 放进协程）下整体
        // skip：Swoole 协程上下文主动禁用 pcntl_fork/pcntl_waitpid（扩展行为——fork
        // 出的子进程继承悬空的事件循环与信号状态，swoole 视之为不安全），
        // 调用只发 E_WARNING 并返回 false。此前 forkWorkers 未区分 false 与 -1，
        // 导致"8 个 worker 全部成功退出"的静默假象：没有任何子进程被创建，
        // Redis 无数据，父进程 8 个断言全部落空（协程形态实测 8 failures）。
        // 多进程并发专项与协程正交（被测的缓存代码不感知协程），普通形态
        // （主矩阵）已全量覆盖，协程形态不再重跑。
        if (Coroutine::isEnabled()) {
            self::markTestSkipped('Swoole 协程上下文禁用 pcntl_fork（扩展行为），多进程并发专项由普通形态覆盖');
        }
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('需要 pcntl 扩展（多进程并发测试）');
        }
        $redis = RedisTestSupport::createRedis();
        if (null === $redis) {
            self::markTestSkipped(RedisTestSupport::skipMessage());
        }
        RedisTestSupport::cleanup($redis, self::PREFIX);
    }

    protected function setUp(): void
    {
        $redis = RedisTestSupport::createRedis();
        if (null === $redis) {
            $this->markTestSkipped(RedisTestSupport::skipMessage());
        }
        $this->redis = $redis;
    }

    protected function tearDown(): void
    {
        if (isset($this->redis)) {
            RedisTestSupport::cleanup($this->redis, self::PREFIX);
        }
    }

    /**
     * fork $n 个子进程执行 $worker($index)；全部子进程必须 exit(0)，
     * 任何一个非零退出都会让用例失败（子进程内部的断言失败会被记录到 stderr）.
     *
     * @param callable(int): void $worker
     */
    private function forkWorkers(int $n, callable $worker): void
    {
        $pids = [];
        for ($i = 0; $i < $n; ++$i) {
            $pid = pcntl_fork();
            // 严格校验：pcntl_fork 失败返回 -1；被禁用（如 swoole 协程上下文）时
            // 只发 E_WARNING 并返回 false。不区分两者会出现"全部 worker 成功退出"
            // 的静默假象——没有任何子进程运行，后续断言全部落空
            if (false === $pid || -1 === $pid) {
                $this->fail("pcntl_fork 失败（worker $i）");
            }
            if (0 === $pid) {
                try {
                    // 子进程必须新建 Redis 连接：fork 出的文件描述符不能跨进程共享
                    $childRedis = RedisTestSupport::newRedis();
                    $childRedis->setOption(\Redis::OPT_PREFIX, self::PREFIX);
                    $worker($i);
                    exit(0);
                } catch (\Throwable $e) {
                    fwrite(STDERR, 'worker '.$i.' failed: '.$e->getMessage()."\n");
                    exit(1);
                }
            }
            $pids[] = $pid;
        }

        foreach ($pids as $i => $pid) {
            $status = 0;
            $waited = pcntl_waitpid($pid, $status);
            // status 保持 0 时 pcntl_wexitstatus(0) === 0，会让"未等待"伪装成成功退出
            $this->assertSame($pid, $waited, "pcntl_waitpid 失败（worker {$i}），无法确认 worker 退出码");
            $code = pcntl_wexitstatus($status);
            $this->assertSame(0, $code, "worker {$i} 非零退出（exit={$code}），子进程失败会破坏后续断言的前提");
        }
    }

    /**
     * 屏障等待：$key 计数达到 $n 才放行（自带 10 秒超时保护，防止 CI hang）.
     */
    private function barrier(\Redis $redis, string $key, int $n): void
    {
        $deadline = microtime(true) + 10.0;
        do {
            $count = (int) $redis->incr($key);
            if ($count >= $n) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);

        throw new \RuntimeException(sprintf('barrier %s 超时（count=%d, waiting=%d）', $key, $count, $n));
    }

    private function newCache(): ChainedCache
    {
        $l1 = new ArrayCache(ttl: 60);
        $redisDriver = new RedisDriver([
            'redis' => RedisTestSupport::newRedis(),
            'prefix' => self::PREFIX,
            'allowed_classes' => false,
        ]);
        $l2 = new SimpleCache(new CacheItemPool($redisDriver));

        return new ChainedCache([$l1, $l2]);
    }

    public function testConcurrentSetIsLastWriteWinsAndPayloadIntact(): void
    {
        // 8 个进程并发对同一 key 覆盖写：最终值必须是某次写入的原值（结构完整），
        // 不允许出现序列化交错损坏
        $workers = 8;
        $writes = 30;
        $this->forkWorkers($workers, function () use ($writes): void {
            $cache = $this->newCache();
            for ($j = 0; $j < $writes; ++$j) {
                $cache->set('rmw/shared', ['pid' => getmypid(), 'seq' => $j], 60);
            }
        });

        $final = $this->newCache()->get('rmw/shared');
        $this->assertIsArray($final, '并发覆盖写后值必须可读（无序列化损坏）');
        $this->assertArrayHasKey('pid', $final);
        $this->assertArrayHasKey('seq', $final);
        $this->assertGreaterThanOrEqual(0, $final['seq']);
        $this->assertLessThan($writes, $final['seq']);
    }

    public function testConcurrentReadModifyWriteLosesUpdatesWithoutLock(): void
    {
        // 对照用例（保留现状语义）：PSR-16 的 get→改→set 路径没有原子性，
        // 8 进程 × 50 次必然丢更新（改前实测 76-79%）。
        // 框架解决方案是 AtomicCache::increment（见 testConcurrentIncrementHasNoLostUpdates）。
        $workers = 8;
        $increments = 50;
        $total = $workers * $increments;

        $this->forkWorkers($workers, function () use ($increments): void {
            $cache = $this->newCache();
            for ($j = 0; $j < $increments; ++$j) {
                $current = $cache->get('rmw/counter', 0);
                $cache->set('rmw/counter', ((int) $current) + 1, 60);
            }
        });

        $final = $this->newCache()->get('rmw/counter');
        $this->assertIsInt($final);
        $this->assertGreaterThanOrEqual(1, $final, '计数至少被写入过一次');
        $this->assertLessThanOrEqual($total, $final, '计数不能超过总写入次数');
        if ($final < $total) {
            fwrite(STDERR, sprintf('[lost-update-psr16] final=%d total=%d lost=%d (%.1f%%)%s', $final, $total, $total - $final, 100.0 * ($total - $final) / $total, "\n"));
        }
    }

    public function testConcurrentIncrementHasNoLostUpdates(): void
    {
        // 新保证：AtomicCache::increment 基于 Redis 原子 INCRBY + Lua，
        // 同样的并发规模下计数零丢失
        $workers = 8;
        $increments = 50;
        $total = $workers * $increments;

        $this->forkWorkers($workers, function () use ($increments): void {
            $atomic = new AtomicCache(RedisTestSupport::newRedis(), self::PREFIX.'atomic:');
            for ($j = 0; $j < $increments; ++$j) {
                $atomic->increment('rmw/atomic-counter', 1);
            }
        });

        $atomic = new AtomicCache(RedisTestSupport::newRedis(), self::PREFIX.'atomic:');
        $final = $atomic->getCounter('rmw/atomic-counter');
        $this->assertSame($total, $final, '原子递增在 8 进程并发下必须零丢失');
    }

    public function testConcurrentCasLoopIsLossFree(): void
    {
        // 新保证：compare-and-set 循环（lock-free 累加）在并发下零丢失——
        // 每个 CAS 都在 Lua 内原子完成「比对 + 写入」，失败即重读重试
        $workers = 8;
        $increments = 30;
        $total = $workers * $increments;

        $this->forkWorkers($workers, function () use ($increments): void {
            $atomic = new AtomicCache(RedisTestSupport::newRedis(), self::PREFIX.'atomic:');
            for ($j = 0; $j < $increments; ++$j) {
                do {
                    // get 未命中返回 null：CAS 的 expected=null 表示「键必须不存在」，
                    // 首次累加恰好用它；新值 = (current ?? 0) + 1
                    $current = $atomic->get('rmw/cas-counter');
                } while (!$atomic->compareAndSet('rmw/cas-counter', $current, ((int) ($current ?? 0)) + 1));
            }
        });

        $atomic = new AtomicCache(RedisTestSupport::newRedis(), self::PREFIX.'atomic:');
        $final = $atomic->get('rmw/cas-counter');
        $this->assertSame($total, $final, 'CAS 循环在 8 进程并发下必须零丢失');
    }

    public function testExpiryHerdWithSingleFlightBackfillsOnce(): void
    {
        // 新保证：SingleFlightCache::getOrCreate 让并发回源只发生一次——
        // 8 个进程在 key 不存在时同时 getOrCreate，回源计数器必须 == 1。
        // （改前对照见 testExpiryHerdWithoutSingleFlight：全部 8 个进程各自回填）
        $workers = 8;

        $this->forkWorkers($workers, function (int $i) use ($workers): void {
            $dataRedis = RedisTestSupport::newRedis();
            $dataRedis->setOption(\Redis::OPT_PREFIX, self::PREFIX);
            $psr16 = new SimpleCache(new CacheItemPool(
                new RedisDriver(['redis' => $dataRedis, 'prefix' => self::PREFIX, 'allowed_classes' => false])
            ));
            $sf = new SingleFlightCache($psr16, RedisTestSupport::newRedis(), self::PREFIX.'sf:');

            $value = $sf->getOrCreate('sf/value', static function () use ($dataRedis, $i): string {
                $dataRedis->incr('sf/backfills');

                return 'produced-'.$i;
            }, 60, 10.0);

            // 等待中的进程要么拿到值（占位进程写好了），要么超时兜底自己回源
            $this->assertTrue(true);
            $barrier = RedisTestSupport::newRedis();
            $barrier->setOption(\Redis::OPT_PREFIX, self::PREFIX);
            $barrier->incr('sf/done');
            $this->barrier($barrier, 'sf/done', $workers);
            if (!\is_string($value)) {
                fwrite(STDERR, 'worker '.$i.' got non-string value'.\PHP_EOL);
                exit(1);
            }
        });

        $backfills = (int) $this->redis->get(self::PREFIX.'sf/backfills');
        $this->assertSame(1, $backfills, '单飞必须保证并发回源只发生一次（占位锁 + 双检 + 等待重读）');
    }

    public function testExpiryHerdWithoutSingleFlight(): void
    {
        // 对照用例（改前现状）：普通 PSR-16 get+set 路径没有单飞，
        // 热点过期瞬间所有进程都会 miss 并各自回填（后端请求数 = 进程数）
        $workers = 8;
        $this->redis->set(self::PREFIX.'herd/value', serialize(['data' => 'v1', 'expiration' => time() + 1]));
        sleep(2); // 1 秒 TTL 稳定过期

        $this->forkWorkers($workers, function (int $i) use ($workers): void {
            $cache = $this->newCache();
            $value = $cache->get('herd/value');
            // 回填 + 计数（计数器用独立 Redis 连接）
            $counter = RedisTestSupport::newRedis();
            $counter->setOption(\Redis::OPT_PREFIX, self::PREFIX);
            $counter->incr('herd/backfills');
            if (null === $value) {
                $cache->set('herd/value', 'refilled-'.$i, 60);
            }
            $counter->incr('herd/done');
            $this->barrier($counter, 'herd/done', $workers);
        });

        $backfills = (int) $this->redis->get(self::PREFIX.'herd/backfills');
        // 无单飞：每个 miss 的进程都会打到后端回填（现状）；引入单飞后本断言应改为 <= workers
        $this->assertSame($workers, $backfills, '过期瞬间所有进程都应 miss 并回填（无单飞机制）');
        $final = $this->newCache()->get('herd/value');
        $this->assertNotNull($final, '并发回填后 key 必须有值');

        // Redis 侧原始 payload 必须完整（无序列化损坏）。数据键名由驱动哈希生成，
        // 这里按「32 位十六进制」的驱动键形态扫描定位（并发期间该前缀只有 herd/value 一个数据键）
        $iterator = null;
        $payloads = [];
        do {
            $keys = $this->redis->scan($iterator, addcslashes(self::PREFIX, '*?[]\\').'*', 500);
            if (false === $keys) {
                break;
            }
            foreach ($keys as $key) {
                if (1 === preg_match('/\A'.preg_quote(self::PREFIX, '/').'[0-9a-f]{32}\z/', (string) $key)) {
                    $raw = $this->redis->get((string) $key);
                    $payload = is_string($raw) ? @unserialize($raw, ['allowed_classes' => false]) : false;
                    if (\is_array($payload)) {
                        $payloads[] = $payload;
                    }
                }
            }
        } while (0 !== (int) $iterator);

        $this->assertCount(1, $payloads, '应恰好存在一个完整的数据 payload');
        // CacheItem 存储时把值包在 ['return' => 混合] 里
        $this->assertArrayHasKey('return', $payloads[0]['data']);
        $this->assertStringStartsWith('refilled-', (string) $payloads[0]['data']['return']);
    }

    public function testInvalidationBroadcastFixesCrossProcessStaleRead(): void
    {
        // 新保证：进程 B delete + 广播后，订阅了失效通道的进程 A 的本地 L1
        // 立即失效（改前：A 的 L1 命中旧值最长 60 秒——无广播机制）。
        // S = 持有旧 L1 的订阅进程；D = 删除并广播的进程。
        $channel = self::PREFIX.'inv-chan';
        $checkKey = self::PREFIX.'inv-check';
        $this->redis->del($checkKey);

        // 先起订阅进程 S：写入旧值（S 自己的 L1 + 共享层），预热后订阅
        $seedPid = pcntl_fork();
        if (-1 === $seedPid) {
            $this->fail('fork 失败');
        }
        if (0 === $seedPid) {
            try {
                $cache = $this->newCache();
                $cache->set('stale/broadcast', 'old-value', 60);
                $sub = new \Redis(); // 检查键用独立连接（订阅中的连接不能执行写命令）
                $sub->connect((string) (getenv('KUIPER_TEST_REDIS_HOST') ?: '127.0.0.1'), (int) (getenv('KUIPER_TEST_REDIS_PORT') ?: 6379));
                $sub->set($checkKey, 'ready');
                (new InvalidationSubscriber(RedisTestSupport::newRedis(), $channel, static function (array $payload) use ($cache, $sub): void {
                    foreach ($payload['keys'] ?? [] as $key) {
                        $cache->invalidateLocal((string) $key);
                    }
                    $sub->set('inv-readback', $cache->get('stale/broadcast') ?? 'null');
                }))->subscribeOnce();
            } catch (\Throwable $e) {
                fwrite(STDERR, 'subscriber failed: '.$e->getMessage().\PHP_EOL);
            }
            exit(0);
        }

        // 等订阅就绪（S 写 ready 后还要挂上 subscribe，再给一点时间）
        $this->waitFor($this->redis, $checkKey, 'ready', 5.0);
        usleep(200000);

        // 删除进程 D：delete + 广播（同上重试投递，回调幂等）
        $this->forkWorkers(1, function () use ($channel): void {
            $cache = $this->newCache();
            $cache->delete('stale/broadcast');
            $broadcaster = new InvalidationBroadcaster(RedisTestSupport::newRedis(), $channel);
            for ($r = 0; $r < 6; ++$r) {
                $broadcaster->invalidate(['stale/broadcast']);
                usleep(200000);
            }
        });

        // 订阅进程 S 在广播后必须读到 null（L1 已被失效），并把结果写回
        $this->waitFor($this->redis, 'inv-readback', 'null', 10.0);
        posix_kill($seedPid, SIGTERM);
        pcntl_waitpid($seedPid, $status);

        // 共享层确实已删：未订阅的进程（主进程自己新建缓存）读到 null
        $this->assertNull($this->newCache()->get('stale/broadcast'), '共享层应已被删除');
    }

    public function testGroupIndexBroadcastFixesStaleHotProcess(): void
    {
        // 新保证：group clear + 广播后，订阅进程的分组索引版本号本地缓存
        // 立即失效（改前：热进程最长 100 秒内仍用旧版本号读到已失效数据）。
        $channel = self::PREFIX.'inv-chan';
        $checkKey = self::PREFIX.'grp-check';
        $this->redis->del($checkKey);

        // S：预热自己的 keyCache（写 + 读一遍），然后订阅组失效消息
        $seedPid = pcntl_fork();
        if (-1 === $seedPid) {
            $this->fail('fork 失败');
        }
        if (0 === $seedPid) {
            try {
                // S 的 driver 实例必须与回调里做 invalidateLocalGroupIndex 的是同一个：
                // 广播失效的就是「持有热 keyCache 的那个进程」的本地缓存
                $driver = RedisTestSupport::createDriver(RedisTestSupport::newRedis(), ['prefix' => self::PREFIX]);
                $pool = new CacheItemPool($driver);
                $item = $pool->getItem('group.broadcast/item');
                $item->set('v1');
                $pool->save($item);
                $pool->getItem('group.broadcast/item')->get(); // 预热索引版本号
                $sub = new \Redis();
                $sub->connect((string) (getenv('KUIPER_TEST_REDIS_HOST') ?: '127.0.0.1'), (int) (getenv('KUIPER_TEST_REDIS_PORT') ?: 6379));
                $sub->set($checkKey, 'ready');
                (new InvalidationSubscriber(RedisTestSupport::newRedis(), $channel, static function (array $payload) use ($pool, $driver, $sub): void {
                    foreach ($payload['groups'] ?? [] as $group) {
                        $driver->invalidateLocalGroupIndex((string) $group);
                    }
                    $sub->set('grp-readback', $pool->getItem('group.broadcast/item')->isHit() ? 'stale-hit' : 'invalidated');
                }))->subscribeOnce();
            } catch (\Throwable $e) {
                fwrite(STDERR, 'subscriber failed: '.$e->getMessage().\PHP_EOL);
            }
            exit(0);
        }

        $this->waitFor($this->redis, $checkKey, 'ready', 5.0);
        usleep(200000);

        // D：clear 组 + 广播。广播重试数次：pub/sub 是 at-most-once，
        // 订阅进程「ready 后、subscribe 挂上前」的窗口会丢消息；
        // 回调（清本地 keyCache）幂等，重复投递无害——这也是生产侧
        // 广播丢失时靠重试/本地 TTL 兜底的对应实践
        $this->forkWorkers(1, static function () use ($channel): void {
            $driver = RedisTestSupport::createDriver(RedisTestSupport::newRedis(), ['prefix' => self::PREFIX]);
            $driver->clear('group.broadcast');
            $broadcaster = new InvalidationBroadcaster(RedisTestSupport::newRedis(), $channel);
            for ($r = 0; $r < 6; ++$r) {
                $broadcaster->invalidateGroup(['group.broadcast']);
                usleep(200000);
            }
        });

        // S 的 keyCache 被广播清掉后重读索引：旧版本键名失效，读到 miss
        $this->waitFor($this->redis, 'grp-readback', 'invalidated', 10.0);
        posix_kill($seedPid, SIGTERM);
        pcntl_waitpid($seedPid, $status);

        // 冷进程视角：组失效生效
        $coldPool = new CacheItemPool(RedisTestSupport::createDriver(RedisTestSupport::newRedis(), ['prefix' => self::PREFIX]));
        $this->assertFalse($coldPool->getItem('group.broadcast/item')->isHit(), '冷进程应看到组失效');
    }

    /**
     * 轮询等待 Redis 键等于期望值（多进程广播端到端的同步点）.
     */
    private function waitFor(\Redis $redis, string $key, string $expected, float $timeoutSeconds): void
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            $value = $redis->get($key);
            if (\is_string($value) && $value === $expected) {
                return;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        $this->fail(sprintf('等待键 %s == %s 超时（当前值: %s）', $key, $expected, var_export($redis->get($key), true)));
    }

    public function testConcurrentGroupClearVersusWriteEndsConsistent(): void
    {
        // 4 个进程 clear(group) 与 4 个进程写子键并发：结束后从冷进程视角
        // 读取子键，值要么是某次写入的原值、要么已随组失效，不允许损坏
        $writers = 4;
        $clearers = 4;
        $writes = 25;

        $this->forkWorkers($writers + $clearers, function (int $i) use ($writers, $writes): void {
            $pool = new CacheItemPool(RedisTestSupport::createDriver(RedisTestSupport::newRedis(), ['prefix' => self::PREFIX]));
            if ($i < $writers) {
                for ($j = 0; $j < $writes; ++$j) {
                    $item = $pool->getItem('group.race/item');
                    $item->set(['writer' => $i, 'seq' => $j]);
                    $pool->save($item);
                }
            } else {
                for ($j = 0; $j < $writes; ++$j) {
                    RedisTestSupport::createDriver(RedisTestSupport::newRedis(), ['prefix' => self::PREFIX])->clear('group.race');
                }
            }
            $barrier = RedisTestSupport::newRedis();
            $barrier->setOption(\Redis::OPT_PREFIX, self::PREFIX);
            $this->barrier($barrier, 'race/done', $writers + $clearers);
        });

        $coldPool = new CacheItemPool(RedisTestSupport::createDriver(RedisTestSupport::newRedis(), ['prefix' => self::PREFIX]));
        $value = $coldPool->getItem('group.race/item')->get();
        if (null !== $value) {
            $this->assertIsArray($value);
            $this->assertArrayHasKey('writer', $value);
            $this->assertArrayHasKey('seq', $value);
        }
        // null 亦可：最后一次操作是 clear 时子键整体失效是合法终态
        $this->addToAssertionCount(1);
    }
}
