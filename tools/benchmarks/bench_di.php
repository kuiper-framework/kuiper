<?php

/*
 * 路径 2 基准：kuiper/di 容器构建。
 *
 * 动态 eval 一条链式依赖的 Bean 族（Di<N>Bean0 ← Di<N>Bean1 ← … ←
 * Di<N>Bean(N-1)，构造器注入前一个 Bean），N=20/50/100 各一组：
 *   - build_ms     ：addDefinitions(N 个 autowire 定义) 后 build() 的耗时
 *   - first_get_ms ：构建后首次 get(链尾 Bean)（触发整条依赖链实例化）
 *   - second_get_ms：同容器第二次 get(链尾 Bean)（命中容器缓存）
 *
 * 每次迭代（含 warmup）都 eval 全新类族：php-di 对已解析过的类有
 * 进程内缓存路径，复用同一类族会让后面的迭代测到空壳；全新类族保证
 * 每次迭代都走完整的定义规范化 + 依赖解析，组间也互不污染。
 *
 * 用法：php tools/benchmarks/bench_di.php [--iterations N] [--json PATH]
 */

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use kuiper\benchmarks\Stats;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/lib/Stats.php';

$options = getopt('', ['iterations:', 'json:']);
$iterations = max(5, (int) ($options['iterations'] ?? 30));
$warmup = 2;
$classLoader = require __DIR__.'/../../vendor/autoload.php';
if (!$classLoader instanceof ClassLoader) {
    throw new RuntimeException('vendor/autoload.php 未返回 ClassLoader');
}

$beanCounts = [20, 50, 100];

// eval 一条链式依赖的 Bean 族，$run 使每次迭代类名不同，返回类名列表（链尾是最后一个）
$evalBeans = static function (int $n, int $run): array {
    $classes = [];
    for ($i = 0; $i < $n; ++$i) {
        $short = "Di{$n}Bean{$i}r{$run}";
        if (0 === $i) {
            eval("namespace kuiper\\bench\\di; final class {$short} {
                public array \$data;
                public function __construct() { \$this->data = range(1, 10); }
            }");
        } else {
            $prev = "Di{$n}Bean".($i - 1)."r{$run}";
            eval("namespace kuiper\\bench\\di; final class {$short} {
                public function __construct(public readonly \\kuiper\\bench\\di\\{$prev} \$prev) {}
            }");
        }
        $classes[] = "kuiper\\bench\\di\\{$short}";
    }

    return $classes;
};

// 一次迭代：构建容器 → 首次 get 链尾 → 二次 get 链尾，返回三段纳秒耗时
$runIteration = static function (int $n, int $run) use ($classLoader, $evalBeans): array {
    $classes = $evalBeans($n, $run);
    $leaf = $classes[$n - 1];
    $definitions = [];
    foreach ($classes as $class) {
        $definitions[$class] = \DI\autowire($class);
    }
    $builder = new ContainerBuilder($classLoader, Config::create([]));
    $builder->addDefinitions($definitions);
    $container = null;
    $buildNs = Stats::timeCall(static function () use ($builder, &$container): void {
        $container = $builder->build();
    });
    $firstNs = Stats::timeCall(static fn () => $container->get($leaf));
    $secondNs = Stats::timeCall(static fn () => $container->get($leaf));

    return [$buildNs, $firstNs, $secondNs];
};

printf(
    "PHP %s | php-di %s | warmup=%d iterations=%d（每组）\n",
    PHP_VERSION,
    \Composer\InstalledVersions::getPrettyVersion('php-di/php-di') ?? 'n/a',
    $warmup,
    $iterations,
);

$groups = [];
foreach ($beanCounts as $n) {
    $total = $warmup + $iterations;
    $buildNs = $firstNs = $secondNs = [];
    for ($i = 0; $i < $total; ++$i) {
        [$b, $f, $s] = $runIteration($n, $i);
        if ($i >= $warmup) {
            $buildNs[] = $b;
            $firstNs[] = $f;
            $secondNs[] = $s;
        }
    }

    $build = Stats::summarize($buildNs);
    $firstGet = Stats::summarize($firstNs);
    $secondGet = Stats::summarize($secondNs);
    $groups["beans_{$n}"] = [
        'metrics' => [
            'build_ms' => $build['metrics']['mean_ms'],
            'first_get_ms' => $firstGet['metrics']['mean_ms'],
            'second_get_ms' => $secondGet['metrics']['mean_ms'],
        ],
        'details' => [
            'iterations' => $iterations,
            'build_p50_ms' => $build['details']['p50_ms'],
            'build_p95_ms' => $build['details']['p95_ms'],
            'first_get_p50_ms' => $firstGet['details']['p50_ms'],
            'first_get_p95_ms' => $firstGet['details']['p95_ms'],
            'second_get_p50_ms' => $secondGet['details']['p50_ms'],
            'second_get_p95_ms' => $secondGet['details']['p95_ms'],
        ],
    ];
}

Stats::renderGroups('DI 容器构建基准（kuiper/di）', $groups);

$jsonFile = isset($options['json']) ? (string) $options['json'] : null;
Stats::writeResult('di', $groups, $jsonFile);
