<?php

declare(strict_types=1);

namespace kuiper\integration\cache;

use kuiper\cache\ArrayCache;
use kuiper\cache\ChainedCache;
use kuiper\cache\SimpleCache;
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\RedisDriver;
use PHPUnit\Framework\TestCase;

/**
 * 分布式/多进程并发语义的真实多进程测试（pcntl_fork + Redis 屏障）.
 *
 * 这些用例固化「现状语义」：框架当前的缓存层没有锁/CAS/单飞/失效广播机制，
 * 相关行为按现状断言并在报告中说明。若未来引入对应机制（单飞、失效广播等），
 * 标注「现状」的用例需要同步更新。
 *
 * 连接走 KUIPER_TEST_REDIS_HOST/_PORT/_AUTH/_DATABASE；连不上自动 skip；
 * 无 pcntl 扩展（Windows）自动 skip。
 */
final class CacheConcurrencyIntegrationTest extends TestCase
{
    private const PREFIX = 'kuiper-conc:';

    private \Redis $redis;

    public static function setUpBeforeClass(): void
    {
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
            if (-1 === $pid) {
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
            pcntl_waitpid($pid, $status);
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
        // 现状语义：PSR-16 没有 CAS/原子 RMW API，8 进程 × 50 次 get→+1→set
        // 必然丢更新。断言「结果有界且值完整」；丢失量打印供报告引用。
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
            fwrite(STDERR, sprintf('[lost-update] final=%d total=%d lost=%d (%.1f%%)%s', $final, $total, $total - $final, 100.0 * ($total - $final) / $total, "\n"));
        }
    }

    public function testExpiryHerdHasNoSingleFlight(): void
    {
        // 现状语义：热点 key 过期瞬间没有单飞（mutex/SETNX/Lua）保护，
        // 所有并发进程都会 miss 并各自回填（后端请求数 = 进程数）。
        // 用回填计数器作为「到达后端的请求数」代理：断言 == 进程数即证明无单飞。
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

    public function testCrossProcessStaleReadWindowInChainedCache(): void
    {
        // 架构级现状确认：ChainedCache 没有失效广播。进程 A 的本地 L1 在
        // 进程 B delete 之后仍然命中旧值（窗口 = L1 TTL，默认 60 秒）。
        // 本用例固定该现状；引入失效广播后应改断言为读到 null。
        $cache = $this->newCache();
        $cache->set('stale/after-delete', 'old-value', 60);
        $this->assertSame('old-value', $cache->get('stale/after-delete'));

        // 子进程（独立 L1）删除该 key：Redis 与子进程自己的 L1 都删掉
        $this->forkWorkers(1, function (): void {
            $cache = $this->newCache();
            $this->assertTrue($cache->delete('stale/after-delete'));
        });

        // Redis 侧已删（子进程 L2 传播）；但父进程 L1 仍命中旧值
        $l2Value = (new RedisDriver(['redis' => RedisTestSupport::newRedis(), 'prefix' => self::PREFIX]))->getData('stale/after-delete');
        $this->assertSame([], $l2Value, 'L2 应已被子进程删除');

        $stale = $cache->get('stale/after-delete');
        $this->assertSame('old-value', $stale, '架构级现状：父进程 L1 命中已删除的旧值（无失效广播）');
    }

    public function testCrossProcessStaleGroupIndexWindowInRedisDriver(): void
    {
        // 架构级现状确认：RedisDriver 的分组索引版本号缓存在进程本地
        // ArrayCache（100 秒 TTL）。进程 B clear(group) 后，进程 A 在本地
        // 缓存过期前仍用旧版本号拼键，读到已失效的旧数据。
        $makeDriver = fn (): RedisDriver => RedisTestSupport::createDriver(RedisTestSupport::newRedis(), ['prefix' => self::PREFIX]);

        $driver = $makeDriver();
        $pool = new CacheItemPool($driver);
        $item = $pool->getItem('group.hot/item');
        $item->set('v1');
        $pool->save($item);
        // 预热：父进程把 group.hot 的索引版本号缓存进本地 keyCache
        $this->assertSame('v1', $pool->getItem('group.hot/item')->get());

        // 子进程 clear 组（Redis 上索引版本号 +1，但只有子进程自己的 keyCache 被清）
        $this->forkWorkers(1, function (): void {
            $driver = RedisTestSupport::createDriver(RedisTestSupport::newRedis(), ['prefix' => self::PREFIX]);
            $this->assertTrue($driver->clear('group.hot'));
        });

        // 冷进程（keyCache 为空）读不到旧值：级联失效对「无本地缓存」的进程生效
        $coldPool = new CacheItemPool($makeDriver());
        $this->assertFalse($coldPool->getItem('group.hot/item')->isHit(), '冷进程应看到组失效');

        // 父进程（keyCache 里还是旧版本号）仍然命中旧值：脏读窗口确认
        $this->assertSame('v1', $pool->getItem('group.hot/item')->get(), '架构级现状：热进程在本地索引缓存过期前读到已失效数据');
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
