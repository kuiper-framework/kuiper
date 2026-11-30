# 日志测试

本文档介绍 Kuiper 日志系统的测试方法，包括单元测试、集成测试和日志输出验证。

## 测试概述

日志系统测试的主要目标：

1. **验证日志记录**: 确保日志按预期记录
2. **验证日志级别**: 确保级别过滤正常工作
3. **验证日志格式**: 确保输出格式正确
4. **验证日志配置**: 确保配置按预期加载

## 单元测试

### 测试日志记录

基本的日志记录测试：

```php
<?php

declare(strict_types=1);

namespace Tests\App\Service;

use App\Service\UserService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

class UserServiceTest extends TestCase
{
    public function testCreateUserLogsInfo(): void
    {
        // 创建 Mock 日志器
        $logger = $this->createMock(LoggerInterface::class);

        // 预期日志器会被调用
        $logger->expects($this->once())
            ->method('info')
            ->with(
                $this->equalTo('Creating user'),
                $this->callback(function ($context) {
                    return isset($context['name'])
                        && isset($context['email'])
                        && $context['name'] === 'John Doe'
                        && $context['email'] === 'john@example.com';
                })
            );

        // 注入 Mock 日志器
        $service = new UserService($logger);

        // 执行测试
        $service->createUser('John Doe', 'john@example.com');
    }

    public function testCreateUserFailureLogsError(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('Failed to create user'),
                $this->callback(function ($context) {
                    return isset($context['error']);
                })
            );

        $service = new UserService($logger);

        // 模拟失败情况
        $this->expectException(\Exception::class);
        $service->createUser('Invalid User', 'invalid-email');
    }
}
```

### 测试日志级别

验证日志级别过滤：

```php
<?php

declare(strict_types=1);

namespace Tests\kuiper\logger;

use kuiper\logger\Logger;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use PHPUnit\Framework\TestCase;

class LoggerLevelTest extends TestCase
{
    public function testLoggerLevelFiltering(): void
    {
        $monolog = new MonologLogger('test');
        $testHandler = new TestHandler();
        $monolog->pushHandler($testHandler);

        // 创建 INFO 级别的日志器
        $logger = new Logger($monolog, 'info');

        // DEBUG 日志应该被过滤
        $logger->debug('This should not be logged');
        // INFO 日志应该被记录
        $logger->info('This should be logged');
        // WARNING 日志应该被记录
        $logger->warning('This should also be logged');

        $records = $testHandler->getRecords();

        // 应该有 2 条记录（INFO 和 WARNING）
        $this->assertCount(2, $records);

        // 第一条是 INFO
        $this->assertEquals('INFO', $records[0]['level_name']);
        $this->assertEquals('This should be logged', $records[0]['message']);

        // 第二条是 WARNING
        $this->assertEquals('WARNING', $records[1]['level_name']);
    }
}
```

## Mock 日志器

### 使用 PHPUnit Mock

```php
<?php

declare(strict_types=1);

namespace Tests\App;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

class MyServiceTest extends TestCase
{
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    public function testSuccessLogsInfo(): void
    {
        $this->logger->expects($this->once())
            ->method('info')
            ->with('Operation completed');

        $service = new MyService($this->logger);
        $service->doSomething();
    }

    public function testFailureLogsError(): void
    {
        $this->logger->expects($this->once())
            ->method('error')
            ->with(
                'Operation failed',
                $this->arrayHasKey('error_code')
            );

        $service = new MyService($this->logger);
        $service->doSomethingThatFails();
    }
}
```

### 使用 NullLogger

对于不需要验证日志的测试，可以使用 `NullLogger`：

```php
<?php

declare(strict_types=1);

namespace Tests\App;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class MyServiceTest extends TestCase
{
    public function testSomething(): void
    {
        // 不关心日志记录时使用 NullLogger
        $service = new MyService(new NullLogger());

        $result = $service->doSomething();
        $this->assertTrue($result);
    }
}
```

### 使用 TestHandler

Monolog 提供的 `TestHandler` 可以捕获所有日志记录：

```php
<?php

declare(strict_types=1);

namespace Tests\kuiper\logger;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\Level;
use PHPUnit\Framework\TestCase;

class LogCaptureTest extends TestCase
{
    private Logger $logger;
    private TestHandler $handler;

    protected function setUp(): void
    {
        $this->logger = new Logger('test');
        $this->handler = new TestHandler();
        $this->logger->pushHandler($this->handler);
    }

    public function testLogMessagesCaptured(): void
    {
        // 执行会产生日志的代码
        $this->logger->info('User logged in');
        $this->logger->error('Database error');

        // 验证日志记录
        $this->assertTrue($this->handler->hasRecord(
            'User logged in',
            Level::Info
        ));

        $this->assertTrue($this->handler->hasRecord(
            'Database error',
            Level::Error
        ));
    }

    public function testLogRecords(): void
    {
        $this->logger->info('User action', ['user_id' => 123]);

        $records = $this->handler->getRecords();

        $this->assertCount(1, $records);
        $this->assertEquals('User action', $records[0]['message']);
        $this->assertEquals(['user_id' => 123], $records[0]['context']);
    }

    public function testLogCount(): void
    {
        $this->logger->debug('Debug 1');
        $this->logger->debug('Debug 2');
        $this->logger->info('Info 1');

        // 总记录数
        $this->assertCount(3, $this->handler->getRecords());

        // 按级别检查
        $this->assertTrue($this->handler->hasRecords(Level::Debug));
        $this->assertTrue($this->handler->hasRecords(Level::Info));
        $this->assertFalse($this->handler->hasRecords(Level::Error));
    }
}
```

## 集成测试

### 测试日志配置

验证日志配置是否正确加载：

```php
<?php

declare(strict_types=1);

namespace Tests\kuiper\logger;

use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use Psr\Container\ContainerInterface;
use kuiper\logger\LoggerFactoryInterface;
use PHPUnit\Framework\TestCase;

class LoggerConfigurationTest extends TestCase
{
    public function testLoggerFactoryIsCreated(): void
    {
        $container = $this->createContainer();

        $loggerFactory = $container->get(LoggerFactoryInterface::class);

        $this->assertInstanceOf(LoggerFactoryInterface::class, $loggerFactory);
    }

    public function testRootLoggerIsCreated(): void
    {
        $container = $this->createContainer();

        $loggerFactory = $container->get(LoggerFactoryInterface::class);
        $logger = $loggerFactory->create();

        $this->assertInstanceOf(\Psr\Log\LoggerInterface::class, $logger);

        // 测试日志是否正常工作
        $logger->info('Test message');
    }

    public function testClassBasedLoggerCreation(): void
    {
        $container = $this->createContainer();

        $loggerFactory = $container->get(LoggerFactoryInterface::class);

        // 为特定类创建日志器
        $logger = $loggerFactory->create('App\\Service\\Database');

        $this->assertInstanceOf(\Psr\Log\LoggerInterface::class, $logger);
    }

    private function createContainer(): ContainerInterface
    {
        // ContainerBuilder 需要 ClassLoader 与 ConfigInterface 两个必需参数
        $classLoader = require __DIR__ . '/../vendor/autoload.php';
        $config = Config::create([
            'application' => [
                'logging' => [
                    'loggers' => [
                        'root' => ['level' => 'debug', 'console' => true],
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());
        $builder->useAttributes(true);

        return $builder->build();
    }
}
```

### 测试多日志器配置

```php
<?php

declare(strict_types=1);

namespace Tests\kuiper\logger;

use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use Psr\Container\ContainerInterface;
use kuiper\logger\LoggerFactoryInterface;
use PHPUnit\Framework\TestCase;

class MultipleLoggerTest extends TestCase
{
    public function testMultipleLoggers(): void
    {
        $container = $this->createTestContainer([
            'application' => [
                'logging' => [
                    'path' => '/tmp/test-logs',
                    'loggers' => [
                        'root' => [
                            'level' => 'info',
                            'console' => false,
                        ],
                        'database' => [
                            'level' => 'debug',
                            // 非根日志器的 file 是完整路径，不会拼接 logging.path
                            'file' => '/tmp/test-logs/database.log',
                        ],
                        'api' => [
                            'level' => 'info',
                            'file' => '/tmp/test-logs/api.log',
                        ],
                    ],
                    'logger' => [
                        'App\\Service\\Database\\' => 'database',
                        'App\\Controller\\Api\\' => 'api',
                    ],
                ],
            ],
        ]);

        $loggerFactory = $container->get(LoggerFactoryInterface::class);

        // 获取所有日志器
        $loggers = $loggerFactory->getLoggers();

        // 应该有 3 个日志器
        $this->assertCount(3, $loggers);

        // 为数据库类创建日志器
        $dbLogger = $loggerFactory->create('App\\Service\\Database\\Connection');
        $dbLogger->debug('Database query');

        // 为 API 控制器创建日志器
        $apiLogger = $loggerFactory->create('App\\Controller\\Api\\UserController');
        $apiLogger->info('API request');
    }

    private function createTestContainer(array $config): ContainerInterface
    {
        $classLoader = require __DIR__ . '/../vendor/autoload.php';

        $builder = new ContainerBuilder($classLoader, Config::create(['application' => $config]));
        $builder->addDefinitions($config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        return $builder->build();
    }
}
```

## 日志输出测试

### 测试文件输出

验证日志是否正确写入文件：

```php
<?php

declare(strict_types=1);

namespace Tests\kuiper\logger;

use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use Psr\Container\ContainerInterface;
use PHPUnit\Framework\TestCase;

class LogFileTest extends TestCase
{
    private string $logDir;
    private string $logFile;

    protected function setUp(): void
    {
        $this->logDir = sys_get_temp_dir().'/test-logs-'.uniqid();
        $this->logFile = $this->logDir.'/test.log';

        // 确保目录存在
        if (!is_dir($this->logDir)) {
            mkdir($this->logDir, 0777, true);
        }
    }

    protected function tearDown(): void
    {
        // 清理测试文件（包括 RotatingFileHandler 生成的带日期后缀的文件）
        foreach ((array) glob($this->logDir.'/*') as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->logDir)) {
            rmdir($this->logDir);
        }
    }

    public function testLogFileIsCreated(): void
    {
        $config = [
            'application' => [
                'logging' => [
                    'path' => $this->logDir,
                    'loggers' => [
                        'root' => [
                            'level' => 'info',
                            'log_file' => 'test.log',
                            'console' => false,
                        ],
                    ],
                ],
            ],
        ];

        $container = $this->createContainer($config);
        $loggerFactory = $container->get('kuiper\logger\LoggerFactoryInterface');
        $logger = $loggerFactory->create();

        // 写入日志
        $logger->info('Test message');

        // 清空缓冲区
        if (function_exists('opcache_reset')) {
            opcache_reset();
        }

        // 验证文件存在
        $this->assertFileExists($this->logFile);

        // 验证文件内容
        $content = file_get_contents($this->logFile);
        $this->assertStringContainsString('Test message', $content);
    }

    public function testLogRotation(): void
    {
        // root 不支持 handlers，轮转需要配置在具名日志器上
        $rotatingLog = $this->logDir.'/rotating.log';
        $config = [
            'application' => [
                'logging' => [
                    'path' => $this->logDir,
                    'loggers' => [
                        'root' => [
                            'level' => 'info',
                            'console' => false,
                        ],
                        'rotating' => [
                            'level' => 'info',
                            // file 是完整路径，rotate 为保留天数
                            'file' => $rotatingLog,
                            'rotate' => 2,
                        ],
                    ],
                    'logger' => [
                        'App\\Rotating\\' => 'rotating',
                    ],
                ],
            ],
        ];

        $container = $this->createContainer($config);
        $loggerFactory = $container->get('kuiper\logger\LoggerFactoryInterface');
        $logger = $loggerFactory->create('App\\Rotating\\Service');

        $logger->info('Test message for rotation');

        // RotatingFileHandler 写入带日期后缀的文件，如 rotating-2025-03-03.log
        $this->assertNotEmpty(glob($this->logDir.'/rotating-*.log'));
    }

    private function createContainer(array $config): ContainerInterface
    {
        $classLoader = require __DIR__ . '/../vendor/autoload.php';

        $builder = new ContainerBuilder($classLoader, Config::create(['application' => $config]));
        $builder->addDefinitions($config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        return $builder->build();
    }
}
```

### 测试 JSON 格式输出

```php
<?php

declare(strict_types=1);

namespace Tests\kuiper\logger;

use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

class JsonLogOutputTest extends TestCase
{
    public function testJsonLogFormat(): void
    {
        $logFile = sys_get_temp_dir().'/test-json-'.uniqid().'.log';

        $logger = new Logger('test');
        $handler = new StreamHandler($logFile);
        $handler->setFormatter(new JsonFormatter());
        $logger->pushHandler($handler);

        $logger->info('User logged in', ['user_id' => 123]);

        $content = file_get_contents($logFile);
        $logData = json_decode($content, true);

        $this->assertIsArray($logData);
        $this->assertEquals('User logged in', $logData['message']);
        $this->assertEquals(123, $logData['context']['user_id']);
        $this->assertEquals('INFO', $logData['level_name']);

        // 清理
        unlink($logFile);
    }
}
```

## 日志级别测试

### 测试级别过滤

```php
<?php

declare(strict_types=1);

namespace Tests\kuiper\logger;

use kuiper\logger\Logger;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use PHPUnit\Framework\TestCase;

class LogLevelFilteringTest extends TestCase
{
    /**
     * @dataProvider logLevelProvider
     */
    public function testLogLevelFiltering(
        string $loggerLevel,
        string $logLevel,
        bool $shouldBeLogged
    ): void {
        $monolog = new MonologLogger('test');
        $handler = new TestHandler();
        $monolog->pushHandler($handler);

        $logger = new Logger($monolog, $loggerLevel);

        $logger->log($logLevel, 'Test message');

        $this->assertEquals(
            $shouldBeLogged,
            $handler->hasRecords($logLevel),
            sprintf(
                'Level %s should %s logged when logger level is %s',
                $logLevel,
                $shouldBeLogged ? 'be' : 'not be',
                $loggerLevel
            )
        );
    }

    public static function logLevelProvider(): array
    {
        return [
            ['info', 'debug', false],
            ['info', 'info', true],
            ['info', 'warning', true],
            ['warning', 'info', false],
            ['warning', 'warning', true],
            ['warning', 'error', true],
        ];
    }
}
```

## 测试最佳实践

### 1. 使用 TestHandler 进行日志断言

```php
<?php

declare(strict_types=1);

namespace Tests\App\Service;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

class PaymentServiceTest extends TestCase
{
    public function testPaymentLogsCorrectly(): void
    {
        // 创建测试日志器
        $testHandler = new TestHandler();
        $logger = new Logger('test', [$testHandler]);

        // 注入到服务
        $service = new PaymentService($logger);

        // 执行操作
        $service->processPayment(100, 'USD');

        // 验证日志
        $this->assertTrue($testHandler->hasRecordThatContains(
            'Processing payment',
            \Monolog\Level::Info
        ));

        $this->assertTrue($testHandler->hasRecordThatPasses(
            function ($record) {
                return isset($record['context']['amount'])
                    && $record['context']['amount'] === 100;
            },
            \Monolog\Level::Info
        ));
    }
}
```

### 2. 隔离日志输出

使用临时目录进行测试：

```php
<?php

declare(strict_types=1);

namespace Tests\kuiper\logger;

use PHPUnit\Framework\TestCase;

abstract class LoggerTestCase extends TestCase
{
    protected string $tempLogDir;

    protected function setUp(): void
    {
        $this->tempLogDir = sys_get_temp_dir().'/kuiper-logs-'.uniqid();
        mkdir($this->tempLogDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->cleanupDirectory($this->tempLogDir);
    }

    private function cleanupDirectory(string $dir): void
    {
        $files = glob($dir.'/*');
        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($dir);
    }

    protected function getLogContent(string $filename): string
    {
        $path = $this->tempLogDir.'/'.$filename;
        $this->assertFileExists($path);

        return file_get_contents($path);
    }
}
```

### 3. 测试协程环境

```php
<?php

declare(strict_types=1);

namespace Tests\kuiper\logger;

use kuiper\logger\processor\CoroutineIdProcessor;
use kuiper\swoole\coroutine\Coroutine;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

class CoroutineLoggingTest extends TestCase
{
    public function testCoroutineIdIsLogged(): void
    {
        if (!Coroutine::isEnabled()) {
            $this->markTestSkipped('Swoole coroutine not enabled');
        }

        $testHandler = new TestHandler();
        $logger = new Logger('test', [$testHandler]);
        $logger->pushProcessor(new CoroutineIdProcessor());

        \Swoole\Coroutine\run(function () use ($logger) {
            $logger->info('Test in coroutine');

            $records = $testHandler->getRecords();
            $this->assertArrayHasKey('cid', $records[0]['extra']);
            $this->assertGreaterThan(0, $records[0]['extra']['cid']);
        });
    }
}
```

### 4. 使用数据提供者测试不同场景

```php
<?php

declare(strict_types=1);

namespace Tests\kuiper\logger;

use PHPUnit\Framework\TestCase;

class LoggerScenariosTest extends TestCase
{
    /**
     * @dataProvider scenarioProvider
     */
    public function testDifferentScenarios(
        string $scenario,
        string $expectedLogLevel,
        array $expectedContext
    ): void {
        $service = $this->createServiceWithMockLogger($expectedLogLevel, $expectedContext);

        $service->{'execute'.$scenario}();
    }

    public static function scenarioProvider(): array
    {
        return [
            ['Success', 'info', ['status' => 'success']],
            ['Failure', 'error', ['error' => 'something failed']],
            ['Retry', 'warning', ['attempt' => 2]],
        ];
    }

    private function createServiceWithMockLogger(
        string $expectedLevel,
        array $expectedContext
    ): MyService {
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);

        $logger->expects($this->once())
            ->method('log')
            ->with(
                $this->equalTo($expectedLevel),
                $this->anything(),
                $this->callback(function ($context) use ($expectedContext) {
                    foreach ($expectedContext as $key => $value) {
                        if (!isset($context[$key]) || $context[$key] !== $value) {
                            return false;
                        }
                    }
                    return true;
                })
            );

        return new MyService($logger);
    }
}
```

## 完整测试示例

### 使用日志的服务的完整测试

```php
<?php

declare(strict_types=1);

namespace Tests\App\Service;

use App\Service\OrderService;
use App\Service\PaymentGateway;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

class OrderServiceTest extends TestCase
{
    private OrderService $orderService;
    private TestHandler $logHandler;
    private PaymentGateway $paymentGateway;

    protected function setUp(): void
    {
        // 创建测试日志器
        $this->logHandler = new TestHandler();
        $logger = new Logger('test', [$this->logHandler]);

        // 创建 Mock 支付网关
        $this->paymentGateway = $this->createMock(PaymentGateway::class);

        // 创建服务
        $this->orderService = new OrderService($logger, $this->paymentGateway);
    }

    public function testSuccessfulOrderLogsInfoAndDebug(): void
    {
        // 配置 Mock
        $this->paymentGateway->expects($this->once())
            ->method('charge')
            ->willReturn(['success' => true, 'transaction_id' => 'txn_123']);

        // 执行操作
        $result = $this->orderService->createOrder([
            'product_id' => 1,
            'quantity' => 2,
        ]);

        $this->assertTrue($result['success']);

        // 验证 INFO 日志
        $this->assertTrue($this->logHandler->hasRecordThatContains(
            'Order created',
            \Monolog\Level::Info
        ));

        // 验证 DEBUG 日志
        $this->assertTrue($this->logHandler->hasRecordThatContains(
            'Payment successful',
            \Monolog\Level::Debug
        ));
    }

    public function testPaymentFailureLogsError(): void
    {
        // 配置 Mock 失败
        $this->paymentGateway->expects($this->once())
            ->method('charge')
            ->willReturn(['success' => false, 'error' => 'Insufficient funds']);

        // 执行操作
        $result = $this->orderService->createOrder([
            'product_id' => 1,
            'quantity' => 2,
        ]);

        $this->assertFalse($result['success']);

        // 验证 ERROR 日志
        $this->assertTrue($this->logHandler->hasRecord(
            'Payment failed: Insufficient funds',
            \Monolog\Level::Error
        ));
    }

    public function testOrderContextIsLogged(): void
    {
        $this->paymentGateway->expects($this->once())
            ->method('charge')
            ->willReturn(['success' => true]);

        $this->orderService->createOrder([
            'product_id' => 42,
            'quantity' => 5,
        ]);

        // 验证上下文数据
        $this->assertTrue($this->logHandler->hasRecordThatPasses(
            function ($record) {
                return isset($record['context']['product_id'])
                    && $record['context']['product_id'] === 42
                    && isset($record['context']['quantity'])
                    && $record['context']['quantity'] === 5;
            },
            \Monolog\Level::Info
        ));
    }
}
```

## 下一步

- 学习 [日志配置](configuration.md) 的更多内容
- 了解 [处理器和格式化器](handlers-formatters.md) 的使用
- 查看 [日志处理器](processors.md) 了解如何增强日志数据
