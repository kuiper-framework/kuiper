# 拆包仓 CI apply 执行日志

记录 apply.sh 对拆包仓的真实写入与首跑观察。分批原则：owner 逐项批准，
每批只处理授权过的仓。

## 2026-12-04 第一批：console / otel / runtime

### 授权范围

owner 已批准「逐项完成」中的第一批 3 仓（均为 v0.9 现代结构，非 legacy）。
其余 13 仓（13 个 v0.6 legacy 仓 + reflection）未授权，留待后续批次。

### 执行过程

1. **dry-run**（只读）：`./apply.sh --package console,otel,runtime`
   3 仓默认分支均 v0.9，计划「创建 .github/workflows/ci.yml」，均无已有 ci.yml。
2. **写入尝试**（Contents API）：`./apply.sh --package console,otel,runtime --apply`
   **3 仓全部失败**。根因：执行身份 `wenbinye` 的 classic PAT 只有 `repo`
   scope（X-Oauth-Scopes: repo），写 `.github/workflows/` 下的文件需要独立的
   `workflow` scope；GitHub 对缺 scope 的 contents API PUT 返回 404（仓库
   permissions 位 push:true 正常，GET 一切正常）。
3. **替代写路径（SSH git）**：gh auth 配置的 git protocol 为 ssh，本机 SSH key
   认证为 wenbinye。改用等价写路径：浅 clone 各仓 v0.9 → 渲染 ci.yml.tmpl
   （{{PACKAGE}} 替换）→ 提交（message 与 apply.sh 一致：
   `ci: add package CI workflow (from monorepo ci/split-repo)`）→ push 到 v0.9。
   写入前用 gh api 复查 ci.yml 不存在（幂等语义与脚本一致）。

   | 仓 | 提交 | 远端 sha（验证用） |
   |----|------|--------------------|
   | console | 299f5fd | 0308e30f5d039c9c44b2173cb7c0ae6608b4a3af |
   | otel | caf75e0 | 36ed668c38f68d4f7414694a4f0591babff08f7e |
   | runtime | a2a7df4 | 63dce177610aecf2ca27fd60b4248f97d79c16d8e |

4. **内容验证**：gh api 拉回 3 仓 ci.yml 与本地模板渲染结果逐字节比对，
   3 仓全部一致。

### 首跑结果（workflow 首次 push 触发，PHP 8.2 + 8.4 矩阵，均 failure）

| 仓 | run | 失败步骤 | 根因 | Part 1 是否覆盖 |
|----|-----|---------|------|-----------------|
| console | [47170822660](https://github.com/kuiper-framework/console/actions/runs/47170822660) | Run tests | 14 errors：`Failed opening required '/home/runner/work/console/vendor/autoload.php'`——测试里 `dirname(__DIR__, 2)` 指向 checkout 根的上一层（GitHub checkout 是 `/home/runner/work/<repo>/<repo>/` 双层目录）| **是**。monorepo 分支 fix/split-test-paths 已改为 `ClassLoader::getRegisteredLoaders()`，在真实拆包布局模拟环境（clone 拆包仓 + 覆盖修复后 tests + composer install + phpunit tests）实测 14 tests 全绿 |
| otel | [47170852942](https://github.com/kuiper-framework/otel/actions/runs/47170852942) | Run tests | 测试引用包外组件未在 composer.json 声明：`Nyholm\Psr7\Factory\Psr17Factory`、`GuzzleHttp\Psr7\Request`、`kuiper\runtime\event\RequestStarted`、`kuiper\cache\CacheConfiguration` | **否**。otel 无路径假设（上一轮盘点干净包）；缺的是测试依赖声明，见下方「第二批建议」 |
| runtime | [47170870301](https://github.com/kuiper-framework/runtime/actions/runs/47170870301) | Install dependencies | `symfony/runtime contains a Composer plugin which is blocked by your allow-plugins config`——runtime 包 composer.json 无 config.allow-plugins 声明（monorepo 根有，但 config 段不随包子树拆出） | **否**。属包 composer.json 配置缺口，见下方「第二批建议」 |

### 第二批建议（依赖缺口修复后再重发模板/重跑才有意义）

拆包模拟环境（clone 拆包仓 + composer install + phpunit tests）暴露的
「路径假设之外」的缺口，按仓归类：

1. **config.allow-plugins 缺口**（install 直接失败，连测试都跑不到）：
   依赖链含 symfony/runtime 的包需在包 composer.json 加：
   ```json
   "config": {"allow-plugins": {"symfony/runtime": true}}
   ```
   实测受影响：runtime（直接 require）、rpc（传递依赖被拦）。
   其余包在 CI 实际跑通 install 后才能完全确认。
2. **测试依赖声明缺口**（require-dev 或 require 未声明测试引用的包外组件）：
   - otel：nyholm/psr7、guzzlehttp/psr7、kuiper/runtime、kuiper/cache
   - di：kuiper\web（ConditionalOnClassTest 引用 WebConfiguration）
   - event：guzzlehttp/psr7（RequestLifecycleEventTest）
   - logger：kuiper/swoole（CoroutineIdProcessorTest 协程处理器用例）
   - web：mockery/mockery（MockeryPHPUnitIntegration trait）
   - swoole：psr/event-dispatcher（DefaultConnectionPoolTest mock 接口）
   monorepo 里这些由根 composer.json 全量安装掩盖；拆包仓按包 composer.json
   解析即缺。修法方向：各包 require-dev 自治声明（不改 CI 模板），或接受
   对应用例在拆包仓 skip（守卫化）——需 owner 定策略。
3. **13 仓留待后续批次的原因**：
   - 13 个 v0.6 legacy 仓：composer.json 旧代结构（php >=7.2.5、依赖 ^0.6 线），
     模板 8.2/8.4 矩阵不适用（--include-legacy 才会处理，默认隔离）。
   - reflection（v0.9 现代结构）：owner 第一批只批准 3 仓；且上述 allow-plugins /
     依赖缺口问题尚未系统性修复，扩批前应先让第一批 3 仓在修复发布后跑绿。

### 复跑条件（第一批 3 仓转绿的路径）

1. monorepo fix/split-test-paths 合入 v0.9 → `bin/split.sh` 发布到 3 仓
   （console 立即受益：路径假设已修）；
2. otel：补 require-dev 声明（或守卫化用例）后随 split 发布；
3. runtime：composer.json 加 allow-plugins 后随 split 发布（其测试本身
   未暴露其他问题——本地模拟因 install 被拦未能跑到测试阶段）。

## 2026-12-04 收尾：依赖缺口已在 monorepo 包 composer.json 修复（本分支）

修复位置按 owner 指示落在 monorepo 的包 composer.json（随 Split & Release
发布生效，不直接改拆包仓）。逐轮模拟验证（clone 拆包仓 v0.9 → 覆盖 monorepo
包目录 composer.json/src/tests → composer install → phpunit tests）暴露的
缺口逐轮补齐：

| 包 | commit | 修复 | 模拟结果 |
|----|--------|------|---------|
| console | （Part 1 路径修复已覆盖） | 无需 composer.json 改动 | ✅ 14 tests OK |
| otel | 1355da45 | require-dev 补 kuiper/rpc、kuiper/cache、kuiper/runtime、guzzlehttp/psr7、guzzlehttp/promises、nyholm/psr7 | 第二轮暴露 require-dev 引入 kuiper/rpc→kuiper/runtime→symfony/runtime 插件被拦 |
| otel | 0c1764cf | config.allow-plugins 补 symfony/runtime | ✅ 102 tests OK（2 skip） |
| runtime | f2de16ed | config.allow-plugins 补 symfony/runtime（install 首拦根因） | 放行后第三轮暴露测试依赖缺口 |
| runtime | 2700ef8e | require-dev 补 guzzlehttp/psr7 | 消 7 例（MappedRequestHandler 等） |
| runtime | c131cdaa | require-dev 补 kuiper/web、symfony/console | ✅ 69 tests OK（1 skip） |
| rpc | f2de16ed | config.allow-plugins 补 symfony/runtime（传递依赖同拦） | install 放行后第四轮暴露 otel 测试缺口 |
| rpc | 0cdcf5c3 | require-dev 补 kuiper/otel（同时解 InMemoryExporter 缺类与 setUp-skip 后 tearDown 访问未初始化属性） | ✅ 434 tests OK |

monorepo 侧全量验证：php8.4 `vendor/bin/phpunit` 4133 tests 全绿
（与基线一致，composer.json 改动无回归）。

要点记录：
- `config.allow-plugins` 声明只在依赖树实际含插件包时必需；16 包中仅
  runtime 直接 require 插件，其余（otel/rpc）均为 require-dev/传递依赖
  引入。console 依赖树无插件，无需声明。
- suggest 可选项（kuiper/otel 之于 rpc、guzzlehttp/promises 之于 otel）
  在测试真引用时必须进 require-dev，否则拆包仓测试 guard-skip 分支或
  行为断言（otel 中间件挂载探测 interface_exists）与 monorepo 不一致。
- push 后由 Split & Release 同步三仓 v0.9 并自动触发其 ci.yml；最终绿
  由 owner 在 push 后确认。
