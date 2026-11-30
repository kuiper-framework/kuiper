# Logger 组件测试指南

## 运行 Swoole 协程测试的方法

### 方法 1: 使用 PHP 一行命令（最简单）

```bash
php -r "
require 'vendor/autoload.php';
\Swoole\Coroutine::run(function () {
    \Swoole\Runtime::enableCoroutine(\SWOOLE_HOOK_ALL);
    passthru('vendor/bin/phpunit tests/logger/LoggerConfigurationTest.php --filter=testCreateRootLoggerWithCoroutineProcessor');
});
"
```

### 方法 2: 使用提供的脚本

```bash
# 运行所有协程相关的测试
./tests/run-coroutine-tests.sh

# 或者使用 PHP 包装器
php tests/run-in-coroutine.php vendor/bin/phpunit tests/logger/ --filter=Coroutine
```

### 方法 3: 在代码中创建协程测试

创建一个专门的测试文件 `tests/logger/LoggerConfigurationCoroutineTest.php`：

```php
<?php

declare(strict_types=1);

namespace kuiper\logger;

use Swoole\Coroutine;
use Swoole\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * @requires extension swoole
 */
class LoggerConfigurationCoroutineTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // 启用 Swoole 协程 Hook
        if (method_exists(Runtime::class, 'enableCoroutine')) {
            Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        } elseif (method_exists(Runtime::class, 'enableHook')) {
            Runtime::enableHook(SWOOLE_HOOK_ALL);
        }
    }

    public function testInCoroutineContext(): void
    {
        $this->assertTrue(Coroutine::isEnabled());
    }

    public function testCoroutineProcessorSelection(): void
    {
        Coroutine::run(function () {
            $config = new LoggerConfiguration();
            // 在协程中测试处理器选择
            $result = $this->callProtectedMethod($config, 'createRootLogger');

            $this->assertContains(
                'kuiper\logger\processor\CoroutineIdProcessor',
                $result['processors']
            );
        });
    }

    private function callProtectedMethod(object $object, string $methodName)
    {
        $method = new \ReflectionMethod($object, $methodName);
        $method->setAccessible(true);
        return $method;
    }
}
```

### 方法 4: 修改现有测试以支持协程

在现有的测试文件中添加协程环境检查和创建：

```php
public function testCreateRootLoggerWithCoroutineProcessor(): void
{
    // 如果协程未启用，在协程中运行测试
    if (!\kuiper\swoole\Coroutine::isEnabled()) {
        \Swoole\Coroutine::run(function () {
            $this->testCreateRootLoggerWithCoroutineProcessor();
        });
        return;
    }

    // 原来的测试代码...
}
```

## 验证协程环境

运行以下命令验证 Swoole 协程是否正常工作：

```bash
# 检查 Swoole 是否安装
php -m | grep swoole

# 检查 Swoole 版本
php --ri swoole

# 测试协程是否启用
php -r "
var_dump(extension_loaded('swoole'));
require 'vendor/autoload.php';
var_dump(\kuiper\swoole\Coroutine::isEnabled());
"
```

## 常见问题

### 1. "Swoole extension or coroutine is not available"

确保：
- Swoole 扩展已安装：`pecl install swoole`
- 协程已启用：使用上述方法之一

### 2. 运行时错误

确保：
- PHP 版本 >= 8.1
- Swoole 版本 >= 4.8
- 已启用 Swoole Hook：`Runtime::enableCoroutine(SWOOLE_HOOK_ALL)`

### 3. 测试仍然跳过

检查协程是否真的启用：
```bash
php -r "
\Swoole\Coroutine::run(function () {
    echo 'Coroutine is running: ' . (\Swoole\Coroutine::isEnabled() ? 'yes' : 'no') . PHP_EOL;
});
"
```

## 推荐方法

对于快速测试，使用 **方法 1**（PHP 一行命令）最方便。

对于 CI/CD 环境，使用 **方法 2**（脚本）更可靠。

对于开发环境，可以创建 **方法 3**（专门的测试文件）来分离协程测试。
