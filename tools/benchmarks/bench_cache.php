<?php

/*
 * 路径 3 基准：缓存驱动 set/get/delete 循环吞吐。
 *
 * 统一走 PSR-16 口径对比：
 *   - file     ：FileDriver → CacheItemPool → SimpleCache（独立临时目录，结束清理）
 *   - ephemeral：Ephemeral（内存驱动）→ CacheItemPool → SimpleCache
 *   - array    ：ArrayCache（PSR-16 直实现）
 *   - redis    ：RedisDriver → CacheItemPool → SimpleCache（本地 Redis 不可用时整组跳过，
 *                可用 KUIPER_BENCH_REDIS_HOST/PORT 覆盖默认 127.0.0.1:6379）
 *
 * 每 op 独立计时：set 3000 次 / get（全命中）3000 次 / delete 1000 次，
 * 键集 1000 个轮转，值 256 字节。
 *
 * 用法：php tools/benchmarks/bench_cache.php [--ops N] [--json PATH]
 */

declare(strict_types=1);

use kuiper\benchmarks\Stats;
use kuiper\cache\ArrayCache;
use kuiper\cache\SimpleCache;
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Ephemeral;
use kuiper\cache\stash\driver\FileDriver;
use kuiper\cache\stash\driver\RedisDriver;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/lib/Stats.php';

$options = getopt('', ['ops:', 'json:']);
$ops = max(100, (int) ($options['ops'] ?? 3000));
$deleteOps = max(50, (int) ($ops / 3));
const KEY_COUNT = 1000;
const VALUE_BYTES = 256;

$value = str_repeat('x', VALUE_BYTES - 12);
$keys = [];
for ($i = 0; $i < KEY_COUNT; ++$i) {
    $keys[] = sprintf('bench:key:%06d', $i);
}

// 每个 PSR-16 实例一组；同一组内 set/get/delete 用同一实例顺序执行
$cacheDir = sys_get_temp_dir().'/kuiper-bench-cache-'.getmypid();
$suites = [
    'file' => static fn (): SimpleCache => new SimpleCache(new CacheItemPool(new FileDriver(['dir' => $cacheDir]))),
    'ephemeral' => static fn (): SimpleCache => new SimpleCache(new CacheItemPool(new Ephemeral())),
    'array' => static fn (): ArrayCache => new ArrayCache(ttl: 3600, capacity: KEY_COUNT * 4),
];

$redis = new Redis();
$redisHost = getenv('KUIPER_BENCH_REDIS_HOST') ?: '127.0.0.1';
$redisPort = (int) (getenv('KUIPER_BENCH_REDIS_PORT') ?: 6379);
if (@$redis->connect($redisHost, $redisPort, 1.0)) {
    $suites['redis'] = static fn (): SimpleCache => new SimpleCache(new CacheItemPool(new RedisDriver(['redis' => $redis])));
} else {
    printf("redis 组跳过：%s:%d 不可用\n", $redisHost, $redisPort);
}

printf(
    "PHP %s | ops=%d（get/set），delete=%d | keys=%d | value=%dB\n",
    PHP_VERSION,
    $ops,
    $deleteOps,
    KEY_COUNT,
    VALUE_BYTES,
);

$groups = [];
foreach ($suites as $name => $factory) {
    $cache = $factory();
    $n = 0;

    $setSamples = Stats::measure(static function () use (&$n, $keys, $cache, $value): void {
        $cache->set($keys[$n++ % KEY_COUNT], $value);
    }, 100, $ops);

    $getSamples = Stats::measure(static function () use (&$n, $keys, $cache): void {
        $cache->get($keys[$n++ % KEY_COUNT]);
    }, 100, $ops);

    $deleteSamples = Stats::measure(static function () use (&$n, $keys, $cache): void {
        $cache->delete($keys[$n++ % KEY_COUNT]);
    }, 50, $deleteOps);

    $set = Stats::summarize($setSamples);
    $get = Stats::summarize($getSamples);
    $delete = Stats::summarize($deleteSamples);
    $groups[$name] = [
        'metrics' => [
            'set_ops_per_sec' => $set['metrics']['ops_per_sec'],
            'get_ops_per_sec' => $get['metrics']['ops_per_sec'],
            'delete_ops_per_sec' => $delete['metrics']['ops_per_sec'],
        ],
        'details' => [
            'set_mean_ms' => $set['metrics']['mean_ms'],
            'get_mean_ms' => $get['metrics']['mean_ms'],
            'delete_mean_ms' => $delete['metrics']['mean_ms'],
            'set_p50_ms' => $set['details']['p50_ms'],
            'get_p50_ms' => $get['details']['p50_ms'],
            'delete_p50_ms' => $delete['details']['p50_ms'],
            'set_p95_ms' => $set['details']['p95_ms'],
            'get_p95_ms' => $get['details']['p95_ms'],
            'delete_p95_ms' => $delete['details']['p95_ms'],
        ],
    ];
}

// 清理 FileDriver 临时目录（基准自身的产物）
if (is_dir($cacheDir)) {
    foreach (glob($cacheDir.'/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($cacheDir);
}

Stats::renderGroups('缓存驱动基准（PSR-16 set/get/delete）', $groups);

$jsonFile = isset($options['json']) ? (string) $options['json'] : null;
Stats::writeResult('cache', $groups, $jsonFile);
