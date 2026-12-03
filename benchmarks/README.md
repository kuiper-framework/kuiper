# 性能基准（benchmarks）

最小性能基准基线（GitHub issue #12，条目 204）。目标：可跑、可比较的三条
性能敏感路径基线数据 + 对比脚本。**不进 CI 门禁**——基准只在本地按需运行，
避免机器差异导致的误报阻塞合并。

## 覆盖路径

| 脚本 | 路径 | 内容 |
|------|------|------|
| `bench_proxy.php` | 代理生成器（`kuiper/rpc`） | `ProxyGenerator::generate()+eval()`：一组是预生成的新接口全路径生成（真实吞吐），一组是同接口重复 generate（eval 跳过，纯生成成本） |
| `bench_di.php` | DI 容器构建（`kuiper/di`） | N=20/50/100 个链式依赖 Bean（构造器注入前一个），测 `build()`、首次 `get()`（触发整链解析）、二次 `get()`（容器缓存命中）。每次迭代 eval 全新类族，避免进程内缓存的空壳迭代 |
| `bench_cache.php` | 缓存驱动（`kuiper/cache`） | 统一 PSR-16 口径的 set/get/delete 循环吞吐：`FileDriver`（独立临时目录）、`Ephemeral`（内存驱动）、`ArrayCache`、本地可用的 `RedisDriver`（`KUIPER_BENCH_REDIS_HOST/PORT` 可覆盖，默认 127.0.0.1:6379；不可用则整组跳过） |

统计口径：`hrtime` 逐次计时，输出 ops/s、mean、p50/p95/p99（核心对比指标
是 ops/s、mean 与 p95，明细只作人工参考）。

## 方案选择：自建轻量基准，未引入 phpbench

- phpbench 是 dev 依赖，会连带数十个传递依赖改动根 composer.lock 全树，
  monorepo 的 `composer-check` / `just verify` 会把这一依赖膨胀带给所有
  贡献者；而本任务只需要固定场景快照 + 对比脚本，phpbench 的
  reporter / 存储仓库 / 参数化矩阵能力用不上。
- 代理生成基准需要每次迭代动态注册新接口（PHP 类表全局累积），
  phpbench 的 revs/iterations 抽象与这种工作负载契合度差。
- 自建脚本零新依赖：`lib/Stats.php`（约 150 行）覆盖计时、百分位与
  JSON 输出。

## 运行

```sh
just bench                 # 跑全部三条路径（结果写 benchmarks/results/*.json）
just bench proxy           # 只跑单路径（proxy|di|cache）
php benchmarks/bench_proxy.php --iterations 200   # 手动调参数试跑
```

要求：

- **必须关闭 Xdebug**（`run_all.php` 已统一加 `-d xdebug.mode=off`）：
  Xdebug 的 512 栈深限制会打断 DI 深依赖链解析，且显著影响计时
  （实测开着 Xdebug 时代理生成吞吐只有关闭后的 1/3）。
- 本机 Redis 默认端口可用时 cache 基准自动包含 redis 组；否则该组跳过。
- **在低负载窗口跑**：实测同一份代码在 load average ≈ 5.7（并行测试在跑）
  时，代理生成吞吐从 ~11k ops/s 掉到 ~3.3k ops/s（-70%）。刷新基线前先用
  `uptime` 确认负载已回落；共享/桌面机器上的绝对值只能当量级参考，
  跨机器数据不可直接对比。

## 与基线对比

```sh
just bench-compare                     # 跑缺失的基准并与 baseline.json 对比
just bench-compare proxy               # 只对比单路径
just bench-compare '' 10               # 阈值改 ±10%（默认 ±20%）
php benchmarks/compare.php --no-run    # 只对比已有 results/*.json，不现场跑
```

判定规则（阈值 T）：

- 吞吐类（`ops_per_sec`）：跌幅 > T% 为回归；耗时类（`*_ms`）：涨幅 > T%
  为回归。
- 超阈值但幅度在 ±3T 以内标黄（噪声区间，建议复跑确认），超出才判红。
- 对比进程退出码：有回归为 2，否则 0（便于脚本化使用）。

## 基线刷新

`benchmarks/baseline.json` 只记录一次「当前性能」快照（含 git HEAD、
PHP/swoole 版本、日期、CPU），默认随仓库保留，**不会自动更新**。有意刷新时：

```sh
just bench-write-baseline
```

刷新原则：基线应反映一个公认的参考点（如某次 release 前的 HEAD）。跨机器、
跨 PHP 版本的数据不可直接对比（compare.php 会在末尾提示两边 PHP 版本）；
升级环境后建议重新记录基线而不是沿用旧数据。
