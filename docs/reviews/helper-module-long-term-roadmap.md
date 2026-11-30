# Kuiper Helper Module 长期规划路线图

**规划周期**: 1-3 个月
**规划级别**: 架构级改进
**目标**: 提升可维护性、可扩展性和自动化水平

---

## 🎯 总体目标

通过系统性的架构重构和工具链集成，将 Helper Component 从"工具类集合"升级为"现代化的、可测试的、可扩展的组件库"。

### 核心价值
- ✅ **可测试性**: 支持单元测试和 Mock
- ✅ **可扩展性**: 支持依赖注入和自定义实现
- ✅ **自动化**: CI/CD 集成和质量门禁
- ✅ **文档完善**: API 文档和使用示例
- ✅ **性能监控**: 基准测试和性能回归检测

---

## 📅 实施时间表

### 第 1 个月：架构重构

#### Week 1-2: Config 类重构

**目标**: 将 Config 类从继承 ArrayIterator 改为组合模式

**当前设计问题**:
```php
// ❌ 当前：继承 ArrayIterator，职责混乱
final class Config extends \ArrayIterator implements ConfigInterface
{
    // 既是配置容器又是数组迭代器
    // API 混乱（既有 get() 又有数组访问）
}
```

**目标设计**:
```php
// ✅ 改进：组合模式，职责分离
final class Config implements ConfigInterface, \IteratorAggregate, \ArrayAccess
{
    private array $data = [];
    private ?ArrayIterator $iterator = null;

    // 配置管理方法
    public function get(string $key, mixed $default = null): mixed {}
    public function set(string $key, mixed $value): void {}
    public function has(string $key): bool {}

    // 迭代器支持
    public function getIterator(): \Traversable
    {
        return $this->iterator ??= new \ArrayIterator($this->data);
    }

    // 数组访问支持
    public function offsetGet(mixed $key): mixed {}
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetExists(mixed $key): bool {}
    public function offsetUnset(mixed $key): void {}
}
```

**重构步骤**:

1. **Week 1: 准备阶段**
   - [ ] 创建配置类接口 `ConfigInterface`（如果不存在）
   - [ ] 分析所有使用 `Config` 类的代码
   - [ ] 确定破坏性变更范围
   - [ ] 制定迁移策略

2. **Week 2: 实施阶段**
   - [ ] 实现 `Config` 类 v2.0（组合版本）
   - [ ] 更新所有公共方法
   - [ ] 保持向后兼容的 API
   - [ ] 完整的测试覆盖

3. **验证清单**:
   ```php
   // 验证所有现有功能正常
   $config = Config::create(['foo' => 'bar']);
   $this->assertEquals('bar', $config->get('foo'));
   $this->assertEquals('bar', $config['foo']); // ArrayAccess
   foreach ($config as $key => $value) {} // IteratorAggregate
   ```

**预期收益**:
- ✅ 单一职责原则（SRP）
- ✅ 更清晰的 API 设计
- ✅ 更容易测试和维护
- ✅ 无破坏性变更

---

#### Week 3-4: Arrays/Text 类支持依赖注入

**目标**: 从静态方法改为实例方法，支持依赖注入

**当前设计问题**:
```php
// ❌ 当前：全静态方法，无法 Mock
class Arrays
{
    public static function flatten(array $arr, int $depth = 1): array
    {
        // ...
    }
}

// 使用：直接调用静态方法
$result = Arrays::flatten($data);
```

**目标设计**:
```php
// ✅ 改进：支持实例化和依赖注入
interface ArrayHelperInterface
{
    public function flatten(array $arr, int $depth = 1): array;
    public function isEmpty(\Countable|array|null $arr): bool;
    // ... 其他方法
}

final class Arrays implements ArrayHelperInterface
{
    // 保留静态方法作为便捷入口（委托给实例方法）
    private static ?ArrayHelperInterface $instance = null;

    public static function flatten(array $arr, int $depth = 1): array
    {
        return self::getInstance()->flatten($arr, $depth);
    }

    public static function setInstance(?ArrayHelperInterface $instance): void
    {
        self::$instance = $instance;
    }

    public static function getInstance(): ArrayHelperInterface
    {
        return self::$instance ??= new self();
    }

    // 实例方法实现
    public function flatten(array $arr, int $depth = 1): array
    {
        // 实际实现
    }
}

// 使用方式：
// 1. 直接使用静态方法（向后兼容）
$result = Arrays::flatten($data);

// 2. 依赖注入（新方式）
class MyService
{
    public function __construct(
        private ArrayHelperInterface $arrays
    ) {}

    public function process(array $data): array
    {
        return $this->arrays->flatten($data);
    }
}
```

**重构步骤**:

1. **创建接口**:
   ```php
   interface ArrayHelperInterface
   {
       public function isEmpty(\Countable|array|null $arr): bool;
       public function flatten(array $arr, int $depth = 1, bool $keepKeys = false): array;
       public function pull(iterable $arr, string|int $name): array;
       // ... 所有方法签名
   }

   interface TextHelperInterface
   {
       public function camelCase(string $str, ?string $delimiter = null): string;
       public function snakeCase(string $str, ?string $delimiter = null): string;
       public function truncate(string $value, int $maxLength, string $suffix = '...'): string;
       // ... 所有方法签名
   }
   ```

2. **重构实现类**:
   - 将静态方法移到实例方法
   - 保留静态方法作为便捷入口
   - 添加 `setInstance()` 支持 Mock

3. **更新测试**:
   ```php
   // 使用 Mock 进行测试
   $mock = $this->createMock(ArrayHelperInterface::class);
   $mock->method('flatten')->willReturn(['expected']);

   Arrays::setInstance($mock);
   $result = Arrays::flatten($data);
   $this->assertEquals(['expected'], $result);
   ```

**预期收益**:
- ✅ 支持单元测试和 Mock
- ✅ 支持依赖注入
- ✅ 向后兼容（静态方法仍然可用）
- ✅ 符合 SOLID 原则

---

### 第 2 个月：CI/CD 集成

#### Week 5-6: PHPStan 静态分析集成

**目标**: 将 PHPStan 集成到 CI/CD 流程

**配置文件**: `.phpstan/phpstan.neon`

```neon
parameters:
    level: 8
    paths:
        - src/helper
    checkMissingIterableValueType: true
    treatPhpDocTypesAsCertain: false
    ignoreErrors:
        # 保留必要的忽略项
        - '#Dynamic method call#'
        - '#Dynamic property assignment#'

    # 报告格式
    reportUnmatchedIgnoredErrors: false
    checkGenericClassInNonGenericObjectType: false
```

**CI 配置**: `.github/workflows/phpstan.yml`

```yaml
name: PHPStan Analysis

on:
    push:
        branches: [ main, develop ]
    pull_request:
        branches: [ main, develop ]

jobs:
    phpstan:
        runs-on: ubuntu-latest

        steps:
            - name: Checkout code
              uses: actions/checkout@v4

            - name: Setup PHP
              uses: shivammathur/setup-php@v2
              with:
                  php-version: '8.2'
                  extensions: mbstring, json
                  coverage: none

            - name: Install Composer dependencies
              run: composer install --no-progress --no-dev --prefer-dist

            - name: Install PHPStan
              run: composer require --dev phpstan/phpstan

            - name: Run PHPStan analysis
              run: vendor/bin/phpstan analyse src/helper --error-format=table

            - name: Upload PHPStan results
              if: always()
              uses: actions/upload-artifact@v3
              with:
                  name: phpstan-results
                  path: phpstan-results.json
```

**质量门禁**:
```yaml
# 在 PR 合并前检查
- name: Check PHPStan baseline
  run: |
    if [ $(phpstan analyse src/helper --error-format=table | grep -c "Error") -gt 0 ]; then
      echo "PHPStan found errors, failing build"
      exit 1
    fi
```

---

#### Week 7-8: 代码覆盖率和质量检查

**目标**: 集成 PHPUnit、PHPMD、PHPCF 到 CI/CD

**完整 CI 配置**: `.github/workflows/ci.yml`

```yaml
name: Helper CI

on:
    push:
        branches: [ main, develop ]
    pull_request:
        branches: [ main, develop ]

jobs:
    test:
        runs-on: ubuntu-latest
        strategy:
            matrix:
                php-version: ['8.1', '8.2', '8.3']

        steps:
            - name: Checkout code
              uses: actions/checkout@v4

            - name: Setup PHP
              uses: shivammathur/setup-php@v2
              with:
                  php-version: ${{ matrix.php-version }}
                  extensions: mbstring, json
                  coverage: xdebug

            - name: Install dependencies
              run: composer install --no-progress --prefer-dist

            - name: Run tests
              run: vendor/bin/phpunit tests/helper/ --coverage-clover=clover.xml

            - name: Upload coverage to Codecov
              uses: codecov/codecov-action@v3
              with:
                  file: ./clover.xml
                  flags: helper

            - name: Check coverage threshold
              run: |
                coverage=$(vendor/bin/phpunit --coverage-text tests/helper/ | grep "Classes:" | awk '{print $2}' | sed 's/%//')
                if (( $(echo "$coverage < 80" | bc -l) )); then
                  echo "Coverage $coverage% is below 80%"
                  exit 1
                fi

    code-quality:
        runs-on: ubuntu-latest

        steps:
            - name: Checkout code
              uses: actions/checkout@v4

            - name: Setup PHP
              uses: shivammathur/setup-php@v2
              with:
                  php-version: '8.2'

            - name: Install dependencies
              run: composer install --no-progress --prefer-dist

            # PHP CS Fixer
            - name: Check code style
              run: |
                  vendor/bin/php-cs-fixer fix --dry-run --diff src/helper
                  if [ $? -ne 0 ]; then
                    echo "Code style issues found"
                    exit 1
                  fi

            # PHPMD
            - name: Run PHPMD
              run: |
                  composer require --dev phpmd/phpmd
                  vendor/bin/phpmd src/helper text codesize,controversial,design

            # PHPStan
            - name: Run PHPStan
              run: vendor/bin/phpstan analyse src/helper --level=8
```

---

### 第 3 个月：性能监控和文档

#### Week 9-10: 性能基准测试自动化

**目标**: 集成性能基准测试到 CI，检测性能回归

**基准测试工具**: PHPBench

```bash
composer require --dev phpbench/phpbench
```

**基准测试类**: `tests/benchmark/HelperBench.php`

```php
<?php

declare(strict_types=1);

namespace Kuiper\tests\benchmark;

use PhpBench\Benchmark\Metadata\Annotations\Iterations;
use PhpBench\Benchmark\Metadata\Annotations\Revs;
use kuiper\helper\Arrays;
use kuiper\helper\Text;
use kuiper\helper\Config;

class HelperBench
{
    /**
     * @Revs(1000)
     * @Iterations(5)
     */
    public function benchArraysFlatten(): void
    {
        $largeArray = array_fill(0, 1000, range(1, 100));
        Arrays::flatten($largeArray);
    }

    /**
     * @Revs(1000)
     * @Iterations(5)
     */
    public function benchTextCamelCase(): void
    {
        Text::camelCase('user_profile_name');
    }

    /**
     * @Revs(1000)
     * @Iterations(5)
     */
    public function benchConfigIsIndexBasedArray(): void
    {
        $config = Config::create(['items' => array_fill(0, 100, 'value')]);
        $config->get('items');
    }
}
```

**运行基准测试**:
```bash
# 运行所有基准测试
vendor/bin/phpbench run tests/benchmark --report=aggregate

# 生成报告
vendor/bin/phpbench run tests/benchmark --report=html
```

**CI 集成**: `.github/workflows/benchmark.yml`

```yaml
name: Performance Benchmarks

on:
    push:
        branches: [ main ]
    pull_request:
        branches: [ main ]

jobs:
    benchmark:
        runs-on: ubuntu-latest

        steps:
            - name: Checkout code
              uses: actions/checkout@v4
              with:
                  fetch-depth: 0  # 获取完整历史用于比较

            - name: Setup PHP
              uses: shivammathur/setup-php@v2
              with:
                  php-version: '8.2'

            - name: Install dependencies
              run: composer install --no-progress --prefer-dist

            - name: Install PHPBench
              run: composer require --dev phpbench/phpbench

            - name: Run benchmarks
              run: vendor/bin/phpbench run tests/benchmark --report=aggregate

            - name: Store benchmark result
              uses: benchmark-action/github-action-benchmark@v1
              with:
                  tool: 'phpbench'
                  output-file-path: benchmark-result.json
                  github-token: ${{ secrets.GITHUB_TOKEN }}
                  auto-push: false

            - name: Comment PR with benchmarks
              if: github.event_name == 'pull_request'
              uses: actions/github-script@v7
              with:
                  github-token: ${{ secrets.GITHUB_TOKEN }}
                  script: |
                    const fs = require('fs');
                    const benchmark = JSON.parse(fs.readFileSync('benchmark-result.json', 'utf8'));
                    const body = `## 性能基准测试结果

                    ${benchmark.map(r => `- **${r.method}**: ${r.mean}ms`).join('\n')}
                    `;
                    github.rest.issues.createComment({
                      issue_number: context.issue.number,
                      owner: context.repo.owner,
                      repo: context.repo.repo,
                      body: body
                    });
```

**性能回归检测**:
```php
// tests/benchmark/PerformanceRegressionTest.php
class PerformanceRegressionTest extends TestCase
{
    public function testArraysFlattenPerformance(): void
    {
        $iterations = 1000;
        $largeArray = array_fill(0, 1000, range(1, 100));

        $start = microtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            Arrays::flatten($largeArray);
        }
        $time = microtime(true) - $start;

        // 性能基线：应该在 100ms 内完成
        $this->assertLessThan(0.1, $time, 'Arrays::flatten() 性能回归');
    }

    public function testTextCamelCasePerformance(): void
    {
        $iterations = 10000;
        $start = microtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            Text::camelCase('user_profile_name');
        }
        $time = microtime(true) - $start;

        // 性能基线：应该在 50ms 内完成
        $this->assertLessThan(0.05, $time, 'Text::camelCase() 性能回归');
    }
}
```

---

#### Week 11-12: API 文档生成

**目标**: 使用 PHPDocumentor 生成完整的 API 文档

**配置文件**: `phpdoc.xml`

```xml
<?xml version="1.0" encoding="UTF-8" ?>
<phpdoc xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xmlns="https://phpdoc.org/phpdoc/phpdoc"
        xsi:schemaLocation="https://phpdoc.org/phpdoc/phpdoc phpdoc.xsd">
    <version number="3.0.0"/>
    <paths>
        <directory>src/helper</directory>
        <output>docs/api</output>
    </paths>

    <parser>
        <target>src/helper</target>
        <extensions>
            <extension>php</extension>
        </extensions>
        <markers>
            <marker>TODO</marker>
            <marker>FIXME</marker>
        </markers>
    </parser>

    <transformer>
        <template>name="clean"</template>
    </transformer>

    <transformations>
        <template name="clean"/>
    </transformations>
</phpdoc>
```

**生成文档**:
```bash
# 安装 PHPDocumentor
composer require --dev phpdocumentor/phpdocumentor

# 生成文档
vendor/bin/phpdoc

# 或者使用 PHPDocX（更现代的文档生成器）
composer require --dev jms/phpdocx
vendor/bin/phpdocx render:html src/helper --output-dir docs/api
```

**API 文档内容**:
- 每个公共方法的详细说明
- 参数和返回值类型
- 使用示例
- 相关方法链接
- 抛出的异常

---

## 📦 交付物清单

### 代码重构
1. Config 类 v2.0（组合模式）
2. ArrayHelperInterface 接口
3. TextHelperInterface 接口
4. Arrays 类重构（支持 DI）
5. Text 类重构（支持 DI）

### CI/CD 配置
1. `.github/workflows/ci.yml` - 完整 CI 流程
2. `.github/workflows/phpstan.yml` - 静态分析
3. `.github/workflows/benchmark.yml` - 性能测试
4. `.phpstan/phpstan.neon` - PHPStan 配置
5. `phpbench.json` - 基准测试配置

### 测试和基准
1. 性能回归测试套件
2. Mock 测试示例
3. 基准测试用例（PHPBench）

### 文档
1. API 文档（PHPDocumentor 生成的 HTML）
2. 重构指南和迁移文档
3. CI/CD 使用手册
4. 性能测试最佳实践

---

## 🎯 成功标准

### 架构重构
- [ ] Config 类使用组合模式
- [ ] Arrays/Text 类支持依赖注入
- [ ] 所有公共接口保持向后兼容
- [ ] 测试覆盖率保持 ≥ 80%

### CI/CD 集成
- [ ] 所有 PR 自动运行 PHPStan
- [ ] 所有 PR 自动运行测试
- [ ] 代码覆盖率自动报告
- [ ] 性能基准测试集成

### 性能监控
- [ ] 建立性能基线
- [ ] 自动检测性能回归
- [ ] 性能报告可视化
- [ ] 性能指标追踪

### 文档完善
- [ ] 生成完整的 API 文档
- [ ] 提供使用示例和最佳实践
- [ ] 重构和迁移指南
- [ ] CI/CD 配置文档

---

## 🚀 实施建议

### 风险控制

1. **分支策略**:
   - 使用功能分支进行重构
   - 定期合并到 develop 分支
   - 保持 main 分支稳定

2. **向后兼容**:
   - 保留旧 API 作为便捷方法
   - 使用 `@deprecated` 标记废弃方法
   - 提供迁移指南和工具

3. **增量发布**:
   - v2.0.0: 引入新接口和实现
   - v2.1.0: 默认使用新实现
   - v3.0.0: 移除废弃代码

### 团队协作

1. **代码审查**:
   - 所有重构需要 Code Review
   - 使用 PR 进行讨论和验证
   - 至少 2 人批准才能合并

2. **知识共享**:
   - 技术分享会讲解重构
   - 文档化设计决策
   - 录制最佳实践视频

3. **质量保证**:
   - QA 团队参与测试
   - 建立 staging 环境验证
   - 灰度发布策略

---

## 📊 预期收益

### 开发效率提升
- **测试效率**: Mock 支持使单元测试更快
- **CI/CD**: 自动化减少手动验证时间
- **文档**: API 文档减少学习成本

### 代码质量提升
- **可维护性**: 清晰的架构易于修改
- **可测试性**: 依赖注入提高测试覆盖率
- **可靠性**: CI/CD 捕捉问题更早

### 性能保证
- **监控**: 持续监控性能指标
- **回归检测**: 自动发现性能退化
- **优化**: 数据驱动的性能优化

---

## 🎓 学习资源

### 架构设计
- **Clean Architecture**: Robert C. Martin
- **Design Patterns**: Gang of Four
- **SOLID Principles**: 面向对象设计原则

### CI/CD
- **GitHub Actions**: 自动化工作流
- **Continuous Integration**: 持续集成最佳实践
- **Quality Gates**: 质量门禁设置

### PHP 工具
- **PHPStan**: 静态分析工具
- **PHPUnit**: 单元测试框架
- **PHPBench**: 性能基准测试

---

## 📝 总结

长期规划将通过系统性的架构重构、CI/CD 集成和性能监控，将 Helper Component 提升到企业级标准。这个过程需要 1-3 个月，但带来的收益是巨大的：

✅ **更易维护** - 清晰的架构和完整的文档
✅ **更易测试** - 依赖注入和 Mock 支持
✅ **更高质量** - 自动化的质量检查
✅ **更高性能** - 持续的性能监控和优化

**下一步**: 开始第 1 个月的 Config 类重构！

---

**规划版本**: 1.0
**规划日期**: 2026-01-14
**下次更新**: 3 个月后或重大里程碑时
