# 测试质量两项试点报告（#28 随机顺序 / #30 变异测试）

> 日期：2026-12-04　基线：v0.9 HEAD `ff54fea4`　分支：`test/quality-pilots`
> 环境：PHP 8.2.35（xdebug 3.5.3 关闭协程干扰）、PHPUnit 11.5.58、22 核
> 局限：本机无 pdo_sqlite，db 包 Sqlite 用例的 158 个错误与试点无关（顺序/随机两种跑法错误集合完全一致，恰证其为确定性环境问题）

> **2026-12-08 补记（根目录清理）**：本报告原位于 `reports/quality-pilots/`，现归档到 `docs/reviews/`；
> 报告涉及的 `infection.json5` 与 `phpunit.pilot-serializer.xml` 因全仓零引用已删除，
> 下方「入仓」表述与 `-c phpunit.pilot-serializer.xml` 配方需按需恢复配置后才能重跑。
> 结论（随机顺序未启用、变异测试仅试点）不受影响。

---

## 一、#28 随机顺序/重复执行试点

### 方法

任务原文的 `--order-by=random --repeat=3` 在 **PHPUnit 11 不可用**：`--repeat`
选项自 PHPUnit 10 起移除（`phpunit --help` 无此选项）；尝试用「同一目录在
testsuite 里列两遍」模拟同进程重复执行，也被 PHPUnit 11 的套件收集去重
拦截（每个文件报 warning `Cannot add file ... as it was already added`，
只执行一遍）。

等效替代方案（比原方案更强）：

| 手段 | 暴露目标 |
|------|---------|
| 多 seed 随机顺序（`--random-order-seed` 固定可复现） | 顺序敏感的跨用例污染 |
| 跨包混合随机（runtime+web 同进程） | 跨包静态状态残留 |
| 全量 unit 套件随机顺序 | 全仓级顺序耦合 |

### 结果

| 套件 | 顺序基线 | random seed 2811 / 2024 / 777 | 说明 |
|------|---------|------|------|
| `runtime/tests` | 69 tests / 139 assertions / 1 skip，全绿 | 三个 seed 全绿，数据与基线一致 | 无差异 |
| `web/tests` | 196 tests / 439 assertions / 2 deprecations，全绿 | 三个 seed 全绿，数据与基线一致 | 无差异 |
| runtime+web 混合同进程 | — | seed 9901 / 5150 / 6007：265 tests / 578 assertions，全绿 | 无差异 |
| 全量 unit 套件 | 3720 tests / 10311 assertions / 158 errors（db sqlite 环境缺驱动） | seed 4242 / 5150：与基线逐项一致（3720/10311/158/8/1/86/50） | 无新增失败 |

**失败用例：0。** 两轮全量随机（不同 seed）的错误集合与顺序基线完全一致，
均为本机缺 pdo_sqlite 的确定性环境错误，无顺序耦合兑现。

### 静态状态盘点（为什么没失败）

1. **背景核实**：TODO 登记文案所称「Application 是静态单例，容器只建一次」
   在 v0.9 HEAD 的 runtime/web 源码中不存在——v0.9 的 `runtime/src/Runtime.php`
   已是实例化工厂模式（`Runtime.php:283` `createApplicationFactory()` 每次闭包
   构造）。该注释是早期版本遗留描述，v0.9 重构已消解该风险面。
2. `web/src/security/SecurityContext.php:53` 的 `private static ?\WeakMap
   $COMPONENT_CACHE` 是唯一的测试可见静态缓存：WeakMap 键为实例、实例回收
   即清空，语义上天然隔离；且 `SecurityContextTest` 已有显式
   `resetComponentCache()`（注释「避免用例之间互相影响」）。
3. **未兑现但存在的风险**：runtime/web 测试共有 **52 处** `putenv`/`$_ENV`
   写入。环境变量是进程级全局状态，当前靠「每个用例自设所需值」侥幸隔离，
   没有统一的 setUp 恢复。一旦某用例改为依赖默认值即会跨用例污染。这是
   随机顺序最大的潜在耦合面（本轮未兑现，不做预防性改动，仅记录）。
4. `runtime/tests/RequestLifecycleTest.php:88` 在任意跑法下都输出
   `dispatch RequestStarted failed: RuntimeException: listener failed` 日志：
   是该测试故意注册的失败监听器（测试错误处理路径的预期产物），与顺序无关。

### 结论与建议

- **全仓随机顺序可行**：3720 用例 × 2 个 seed 无新增失败；runtime/web 混合
  进程也稳定。
- 建议按 TODO #28 原设计加**定期（非门禁）CI job**：
  `vendor/bin/phpunit --testsuite unit --order-by=random --no-progress`；
  失败时用 `--random-order-seed=<seed>`（日志首行输出 seed）复现。
- 前提注意：swoole 协程用例在 xdebug 开启下有已知 segfault 风险（本机经验），
  随机 job 需与覆盖率一样禁用 xdebug（`-d xdebug.mode=off`）。
- 若未来随机 job 出现顺序性失败，优先排查环境变量残留（52 处 putenv），
  可给 env 类测试统一引入「记录/恢复环境」的 base TestCase。

---

## 二、#30 变异测试试点（serializer 包）

### 工具与配置

| 项 | 选择 | 理由 |
|----|------|------|
| Infection | **0.29.14 phar**（不入 composer） | 最新 0.35 要求 PHP ^8.3，仓库主力 PHP 8.2；phar 对仓库侵入最小（composer.json/lock 零改动）。`sha256sum` 见下 |
| coverage driver | xdebug `mode=coverage` | 本机无 pcov；serializer 无 swoole 协程，无 xdebug segfault 风险 |
| 配置 | `infection.json5` 入仓 | source 限 `serializer/src/`，timeout 10s，logs 双份 |
| 套件 | `phpunit.pilot-serializer.xml` 入仓 | 仅 serializer 套件；Infection 的 `--test-framework-options` 无法拆分 `-c` 参数，改走官方 `--skip-initial-tests` + 预生成 coverage 流程 |
| 线程 | `--threads=4` | 22 核机器留余量给并行 worker，全程 18s |
| 产物 | `infection.log` / `infection-summary.log` / `.phpunit.cache` / `/cache/valinor/` | 全部进 `.gitignore` |

```text
infection.phar (0.29.14) sha256:
f78ba700f2723b74f6d2f0d376e30985c8acac60773162007e9dd47b567f4a76
```

运行配方：

```bash
# 1. 生成 initial coverage（xdebug）
XDEBUG_MODE=coverage php -d xdebug.mode=coverage vendor/bin/phpunit \
  -c phpunit.pilot-serializer.xml --coverage-xml=/tmp/inf/coverage-xml \
  --log-junit=/tmp/inf/junit.xml --no-progress
# 2. 变异测试
XDEBUG_MODE=coverage php -d xdebug.mode=coverage infection.phar \
  --skip-initial-tests --coverage=/tmp/inf --threads=4 --only-covered \
  --test-framework-options='--no-progress'
```

### MSI 结果（三轮，测试补强驱动）

| 轮次 | 变异体 | killed | escaped | MSI | 说明 |
|------|-------|--------|---------|-----|------|
| 基线 | 678 | 395 | 280 | **58%** | 原有 193 tests / 381 assertions |
| 补强后 | 732 | 549 | 180 | **75%** | 新测试覆盖了新行（+46 变异体），净杀 100+ |
| 探针修正后（终态） | 732 | **551** | **178** | **75%** | `__wakeup` 探针修正对象注入防护的杀伤（详见「探针教训」） |

> `--only-covered` 下 Mutation Code Coverage 恒为 100%。

### 幸存变异体分类（280 → 178）

**测试缺口（已补断言，三类 commit）**：

| 缺口类型 | 代表变异 | 修复 |
|---------|---------|------|
| 安全闸门零测试 | 删 `checkClassAllowed` 调用、黑名单数组项删除、`unserialize allowed_classes=false→true`、normalizer 注入校验反转 | ✅ `SecurityGateTest`（17 tests）：strict_mode 白名单/通配符、危险类黑名单全项参数化+子类、v0.8 报文对象注入防护、构造器校验 |
| 异常契约只有子串断言 | Concat/Throw_/边界整数大 Survivor：消息拼接顺序、code 缺省、JSON 大小边界、递归深度边界、多维数组 dimension | ✅ `ExceptionMessagesTest`（19 tests）：精确 message/code/边界值契约 |
| metadata 行为只数个数 | substr 偏移/lcfirst/正则锚点/参数个数/可见性过滤/SerializeName 传播/缓存命中顺序（`??` 交换）/TTL 删除/clear 删除 | ✅ `ClassMetadataFactoryParseTest`（6 tests）+ `ClassMetadataFactoryCacheTest` 增 4 用例（CountingCachePool spy） |

**等价变异 / 合理幸存（不改）**：

- `ProtectedVisibility`/`PublicVisibility`（7 处）：protected→private、
  public→protected 无子类覆盖、无外部调用——行为等价。
- 防御性 `instanceof` 恒真（`ExceptionNormalizer:29`、`DateTimeNormalizer:27`、
  `ValinorSerializerAdapter:91` 等 10 余处）：参数类型声明已保证。
- `json_decode` depth 512±1（5 处）：需 511+ 层嵌套才可区分，魔鬼细节，
  补测试成本高于价值。
- 日志上下文数组项（`ArrayItem`/`ArrayItemRemoval` on logger calls，5 处）：
  日志字段非行为契约。
- `AssignCoalesce ??= → =`（`ClassMetadataFactory:162`）：仅性能语义。
- `normalizeWithDepth` composite null 分支（`Serializer:189/190`）：已有
  union-null 用例走 `allowsNull` 短路，变异不可区分。
- `set_error_handler` 返回值（`ExceptionNormalizer:145`）：PHPUnit 不转换
  notice 为失败，等价。
- ExceptionNormalizer `payload()` visibility（`:53`）：同命名空间测试直调，
  protected 变异不破坏。

**记录在案的低价值幸存**（`infection.log` 178 条，不阻塞）：
`SerializerConfiguration` 32 条（DI 装配分支，需容器级集成测试覆盖，本轮
范围外）、`TypeValidationCodeGenerator` 15 条（float/bool match arm 需
类型级验证器用例，建议随 rpc/cache 推广时一并补）。

### 探针教训（值得记录）

`unserialize` 重建对象**不调用 `__construct`**——首轮对象注入防护测试用
构造函数计数探针，变异体（`allowed_classes=false→true`）依然「全绿」逃逸。
副作用探针必须挂 `__wakeup()`（unserialize 还原完成时必然触发）才能观测
「报文中的对象被复活」。这正是变异测试的价值：它抓住了「测试在跑、断言
测不到行为」的假防护。

### 结论与建议

- serializer MSI **58% → 75%**；测试 193→239（+46），断言 381→472+。
  剩余 179 个幸存变异体中可行动的（等价/低价值/范围外）均已归类，
  无已知「真缺口未修」。
报告产物：`infection.log`（幸存变异体全量明细）不入仓，按需用上述配方重新生成。
- **发现的最重缺口是安全面零测试**：strict_mode 白名单、危险类黑名单、
  v0.8 报文 `allowed_classes` 防护此前完全没有断言，删除安全检查代码
  测试依然全绿。错误报文 RPC 兼容（0.8/0.9 双格式）的关键函数
  `decodePayload` 现在有完整正反路径覆盖。
- **值得推广**，建议顺序：
  1. `jsonrpc`（错误报文消费方，与 serializer 的 ExceptionNormalizer 同一
     兼容链路，当前仅 10 tests，缺口密度预计更高）；
  2. `cache`（FileDriver 已有 fail-closed 历史修复，变异可验证防护语义）；
  3. `rpc`（编解码正确性关键，但含 swoole 依赖需处理 coverage driver）。
- 运行成本可接受（18s / 4 threads / 包级 scope），CI 可做定期 job 非门禁；
  推广时复用 `--skip-initial-tests` 配方控制 CPU。
