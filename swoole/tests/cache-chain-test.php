<?php

/*
 * 复刻 dev 报错链路的并发测试：
 * CacheItemPool->save → CacheItem->save → Composite->storeData → actOnAll
 * → RedisDriver->storeData → 池化 Redis 代理 setex → PoolHelper::call(take/release)
 * → SimplePool->release → Channel->push
 *
 * 用法: php cache-chain-test.php [协程数] [每协程迭代数]
 */

require __DIR__.'/../../vendor/autoload.php';

use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Composite;
use kuiper\cache\stash\driver\RedisDriver;
use kuiper\swoole\coroutine\Coroutine;
use kuiper\swoole\pool\ConnectionProxyGenerator;
use kuiper\swoole\pool\PoolFactory;
use Symfony\Component\Cache\Adapter\RedisAdapter;

$COC = (int) ($argv[1] ?? 50);
$ITER = (int) ($argv[2] ?? 200);

$poolFactory = new PoolFactory(true);
$GLOBALS['created'] = 0;

// 与 CacheConfiguration::redis() 相同的池化代理构造
$redisProxy = ConnectionProxyGenerator::create($poolFactory, Redis::class, static function () {
    $GLOBALS['created']++;

    return RedisAdapter::createConnection('redis://redis:6379', []);
});

$redisDriver = new RedisDriver(['redis' => $redisProxy, 'prefix' => 'chaintest:']);
$composite = new Composite(['drivers' => [$redisDriver]]);
$itemPool = new CacheItemPool($composite);

Coroutine::enable();

$ok = 0;
$exceptions = [];
$firstTrace = '';
$t0 = microtime(true);

Co\run(function () use ($itemPool, $COC, $ITER, &$ok, &$exceptions, &$firstTrace) {
    for ($c = 0; $c < $COC; $c++) {
        Swoole\Coroutine::create(function () use ($itemPool, $c, $ITER, &$ok, &$exceptions, &$firstTrace) {
            for ($i = 0; $i < $ITER; $i++) {
                $key = sprintf('session:sess_%d_%d', $c, $i % 20);
                try {
                    $item = $itemPool->getItem($key);
                    $item->set(['user_id' => $c, 'i' => $i, 'ts' => microtime(true)]);
                    $item->expiresAfter(1800);
                    $itemPool->save($item);
                    $ok++;
                } catch (Throwable $e) {
                    $exceptions[get_class($e).': '.$e->getMessage()] = ($exceptions[get_class($e).': '.$e->getMessage()] ?? 0) + 1;
                    if ('' === $firstTrace) {
                        $firstTrace = get_class($e).': '.$e->getMessage()."\n"
                            .$e->getTraceAsString()."\n";
                    }
                }
            }
        });
    }
});

$el = microtime(true) - $t0;
printf("实际创建连接数=%d\n协程=%d 迭代=%d 总保存=%d 成功=%d 异常=%d 耗时=%.1fs qps=%.0f\n",
    $GLOBALS['created'], $COC, $ITER, $COC * $ITER, $ok, array_sum($exceptions), $el, $ok / $el);

$pools = (new ReflectionProperty(PoolFactory::class, 'pools'))->getValue($poolFactory);
foreach ($pools as $pool) {
    printf("池[%s] connections=%d\n", $pool->getName(), $pool->getConnectionsCount());
}

if ($exceptions) {
    echo "\n异常汇总:\n";
    foreach ($exceptions as $msg => $n) { echo "  [$n] $msg\n"; }
    echo "\n首个异常堆栈:\n$firstTrace";
} else {
    echo "\n零异常\n";
}
