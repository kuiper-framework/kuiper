<?php

/*
 * 路径 1 基准：kuiper/rpc ProxyGenerator 生成代理类的吞吐。
 *
 * v0.9 的类名由接口名 sha1 决定（同一接口重复 generate 产生同一类名，
 * eval 对已存在类直接跳过），因此「完整生成」组预先 eval 一批 extends
 * 同一基准接口的动态子接口，每次迭代生成一个新名字的代理，保证每次
 * 都走 generate + eval 全路径。cached 组则对同一接口重复 generate
 * （eval 跳过），衡量生成器本身的纯成本。
 *
 * 用法：php tools/benchmarks/bench_proxy.php [--warmup N] [--iterations N] [--json PATH]
 */

declare(strict_types=1);

use kuiper\benchmarks\Stats;
use kuiper\benchmarks\fixtures\rpc\BenchServiceInterface;
use kuiper\rpc\client\ProxyGenerator;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/lib/Stats.php';
require __DIR__.'/fixtures/rpc/BenchServiceInterface.php';

$options = getopt('', ['warmup:', 'iterations:', 'json:']);
$warmup = max(1, (int) ($options['warmup'] ?? 100));
$iterations = max(10, (int) ($options['iterations'] ?? 2000));

printf(
    "PHP %s | swoole %s | warmup=%d iterations=%d\n",
    PHP_VERSION,
    phpversion('swoole') ?: 'n/a',
    $warmup,
    $iterations,
);

$generator = new ProxyGenerator();

// 预注册 warmup + iterations 个动态子接口（接口注册成本移出计时区间）
$interfaceNames = [];
$evalInterface = static function (string $short): void {
    eval("namespace kuiper\\bench\\proxy; interface {$short} extends \\kuiper\\benchmarks\\fixtures\\rpc\\BenchServiceInterface {}");
};
for ($i = 0; $i < $warmup + $iterations; ++$i) {
    $short = "Generated{$i}";
    $evalInterface($short);
    $interfaceNames[] = "kuiper\\bench\\proxy\\{$short}";
}

$memoryBefore = memory_get_peak_usage(true);

// 组 1：新接口 generate + eval 全路径
$fullSamples = Stats::measure(
    static function (int $i) use ($generator, $interfaceNames): void {
        $generator->generate($interfaceNames[$i])->eval();
    },
    $warmup,
    $iterations,
);

// 组 2：同一接口重复 generate（eval 第二次起跳过）
$cachedSamples = Stats::measure(
    static function () use ($generator): void {
        $generator->generate(BenchServiceInterface::class)->eval();
    },
    $warmup,
    $iterations,
);

$groups = [
    'generate_eval' => Stats::summarize($fullSamples),
    'generate_eval_cached' => Stats::summarize($cachedSamples),
];
$groups['generate_eval']['details']['peak_memory_mb'] = round(memory_get_peak_usage(true) / 1048576, 1);

Stats::renderGroups('代理生成器基准（ProxyGenerator）', $groups);

$jsonFile = isset($options['json']) ? (string) $options['json'] : null;
Stats::writeResult('proxy', $groups, $jsonFile);
