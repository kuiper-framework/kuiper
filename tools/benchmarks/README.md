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
just bench                                       # 跑全部三条路径（结果写 tools/benchmarks/results/*.json）
just bench proxy                                 # 只跑单路径（proxy|di|cache）
php tools/benchmarks/bench_proxy.php --iterations 200   # 手动调参数试跑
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
just bench-compare                           # 跑缺失的基准并与 baseline.json 对比
just bench-compare proxy                     # 只对比单路径
just bench-compare '' 10                     # 阈值改 ±10%（默认 ±20%）
php tools/benchmarks/compare.php --no-run    # 只对比已有 results/*.json，不现场跑
```

判定规则（阈值 T）：

- 吞吐类（`ops_per_sec`）：跌幅 > T% 为回归；耗时类（`*_ms`）：涨幅 > T%
  为回归。
- 超阈值但幅度在 ±3T 以内标黄（噪声区间，建议复跑确认），超出才判红。
- 对比进程退出码：有回归为 2，否则 0（便于脚本化使用）。

## 周度趋势 job（bench-weekly，CI，非门禁）

`.github/workflows/bench-weekly.yml` 每周一 05:00 UTC（北京时间 13:00）自动
跑一轮三路径基准（也支持 workflow_dispatch 手动触发），与本地运行互补：

- **快照入库**：三份结果合并为 `tools/benchmarks/results/<ISO 日期>.json`
  （`run_all.php --snapshot`，baseline.json 同构）提交回仓
  （committer 为 github-actions[bot]；`results/.gitignore` 只放行 ISO 日期
  命名的快照，本地产物仍忽略）。同日重跑覆盖同日文件，无变化跳过提交。
- **周环比对比**（`trend.php`）：与仓库里已入库的上一份快照对比，超 ±20%
  的指标在 job log 标红并写入 run 的 step summary。**非门禁**——趋势观察
  用，回归不 fail；把 workflow 顶层 `env.TREND_GATE` 改为 `'true'` 可切换
  成门禁模式（回归使 job 转红），默认关。
- **环境同构**：快照都产自同一 runner 规格（ubuntu-latest + PHP 8.3 +
  Redis 7 service，无 swoole），周环比可比；与 baseline（本机数据）的
  对比是另一回事，跨机器数字不可直接比较。
- **首跑无对比**：仓库里没有更早快照时只入库数据、跳过对比，summary 会
  说明。schedule 只在默认分支生效（workflow 文件合并进默认分支后定时任务
  才启动），与 deps-weekly 相同。

本地复现 CI 流程：

```sh
php tools/benchmarks/run_all.php --snapshot tools/benchmarks/results/$(date -u +%F).json
php tools/benchmarks/trend.php --current tools/benchmarks/results/<日期>.json \
  --previous tools/benchmarks/results/<上一日期>.json --threshold 20
```

`trend.php` 与 `compare.php` 的判定规则共享 `lib/Diff.php`（吞吐跌超阈值 /
耗时涨超阈值为回归，±3T 内视为噪声区间），两边口径一致。

## 基线刷新

`tools/benchmarks/baseline.json` 只记录一次「当前性能」快照（含 git HEAD、
PHP/swoole 版本、日期、CPU），默认随仓库保留，**不会自动更新**。有意刷新时：

```sh
just bench-write-baseline
```

刷新原则：基线应反映一个公认的参考点（如某次 release 前的 HEAD）。跨机器、
跨 PHP 版本的数据不可直接对比（compare.php 会在末尾提示两边 PHP 版本）；
升级环境后建议重新记录基线而不是沿用旧数据。
