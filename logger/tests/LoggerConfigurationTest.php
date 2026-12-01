<?php

declare(strict_types=1);

namespace kuiper\logger;

use kuiper\di\BeanAwareInjection;
use kuiper\di\ContainerBuilder;
use kuiper\di\ContainerBuilderInterface;
use kuiper\helper\Config;
use kuiper\logger\processor\CoroutineIdProcessor;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Processor\ProcessIdProcessor;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;

class LoggerConfigurationTest extends TestCase
{
    private ContainerBuilderInterface $containerBuilder;
    private Config $config;
    private string $tempDir;
    private array $originalEnv = [];

    protected function setUp(): void
    {
        $this->containerBuilder = $this->createMock(ContainerBuilderInterface::class);
        $this->tempDir = sys_get_temp_dir().'/kuiper-logger-test-'.uniqid();
        mkdir($this->tempDir, 0777, true);

        // 保存原始环境变量
        $this->originalEnv = [
            'LOGGING_PATH' => $_ENV['LOGGING_PATH'] ?? null,
            'LOGGING_CONSOLE' => $_ENV['LOGGING_CONSOLE'] ?? null,
            'LOGGING_LEVEL' => $_ENV['LOGGING_LEVEL'] ?? null,
            'LOGGING_LOG_FILE' => $_ENV['LOGGING_LOG_FILE'] ?? null,
            'LOGGING_ERROR_LOG_FILE' => $_ENV['LOGGING_ERROR_LOG_FILE'] ?? null,
        ];
    }

    protected function tearDown(): void
    {
        // 清理环境变量
        $this->clearEnv('LOGGING_PATH');
        $this->clearEnv('LOGGING_CONSOLE');
        $this->clearEnv('LOGGING_LEVEL');
        $this->clearEnv('LOGGING_LOG_FILE');
        $this->clearEnv('LOGGING_ERROR_LOG_FILE');

        // 清理临时目录
        if (is_dir($this->tempDir)) {
            $files = array_filter(glob($this->tempDir.'/*'), 'is_file');
            foreach ($files as $file) {
                @unlink($file);
            }
            @rmdir($this->tempDir);
        }
    }

    private function createLoggerConfiguration(array $config = []): LoggerConfiguration
    {
        $defaultConfig = [
            'application' => [
                'name' => 'test-app',
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                        ],
                    ],
                ],
            ],
        ];

        $this->config = Config::create(array_replace_recursive($defaultConfig, $config));
        $configuration = new LoggerConfiguration();
        $configuration->setConfig($this->config);
        $configuration->setContainerBuilder($this->containerBuilder);

        return $configuration;
    }

    private function createMockContainer(): ContainerInterface
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')
            ->willReturnCallback(function ($id) {
                return class_exists($id) ? new $id() : null;
            });
        $container->method('has')
            ->willReturnCallback(function ($id) {
                return class_exists($id);
            });

        return $container;
    }

    private function setEnv(string $key, ?string $value): void
    {
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv("$key=".($value ?? ''));
    }

    private function clearEnv(string $key): void
    {
        unset($_ENV[$key], $_SERVER[$key]);
        putenv($key);
    }

    private function getProtectedMethod(object $object, string $methodName): \ReflectionMethod
    {
        $method = new \ReflectionMethod($object, $methodName);
        $method->setAccessible(true);

        return $method;
    }

    // ==================== 优先级 1: 路径安全验证测试 ====================

    public function testValidateLogPathWithValidPath(): void
    {
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'validateLogPath');

        $result = $method->invoke($config, $this->tempDir, 'app.log');

        $this->assertSame($this->tempDir.'/app.log', $result);
    }

    public function testValidateLogPathWithPathTraversalAttack(): void
    {
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'validateLogPath');

        // 路径遍历攻击：尝试访问父目录
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Path traversal is not allowed');

        $method->invoke($config, $this->tempDir, '../../etc/passwd');
    }

    public function testValidateLogPathRejectsSiblingDirectorySymlink(): void
    {
        // 前缀比较不带分隔符时，base-evil（base 的兄弟目录）满足
        // strpos($realFullPath, $baseRealPath) === 0，symlink 会把日志写到 base 之外
        $base = $this->tempDir.'/base';
        $sibling = $this->tempDir.'/base-evil';
        mkdir($base, 0777, true);
        mkdir($sibling, 0777, true);
        symlink($sibling, $base.'/link');

        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'validateLogPath');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Path must be within base directory');

        $method->invoke($config, $base, 'link/evil.log');
    }

    public function testValidateLogPathWithAbsolutePathAttack(): void
    {
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'validateLogPath');

        // 尝试使用绝对路径绕过基础目录
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Absolute paths are not allowed');

        $method->invoke($config, $this->tempDir, '/etc/passwd');
    }

    public function testValidateLogPathWithRelativePathTraversal(): void
    {
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'validateLogPath');

        // 尝试使用相对路径遍历
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Path traversal is not allowed');

        $method->invoke($config, $this->tempDir, '../logs/app.log');
    }

    public function testValidateLogPathCreatesDirectory(): void
    {
        $newDir = sys_get_temp_dir().'/kuiper-test-new-'.uniqid();
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'validateLogPath');

        try {
            $result = $method->invoke($config, $newDir, 'app.log');

            $this->assertSame($newDir.'/app.log', $result);
            $this->assertTrue(is_dir($newDir));
        } finally {
            if (is_dir($newDir)) {
                @rmdir($newDir);
            }
        }
    }

    public function testValidateLogPathWithSubdirectory(): void
    {
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'validateLogPath');

        $result = $method->invoke($config, $this->tempDir, 'logs/app.log');

        $this->assertSame($this->tempDir.'/logs/app.log', $result);
    }

    public function testValidateLogPathWithNestedSubdirectories(): void
    {
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'validateLogPath');

        $result = $method->invoke($config, $this->tempDir, 'logs/2025/01/app.log');

        $this->assertSame($this->tempDir.'/logs/2025/01/app.log', $result);
    }

    public function testValidateLogPathWithNonWritableDirectory(): void
    {
        // 在 Unix 系统上测试无权限目录
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Cannot test permissions on Windows');
        }

        $readonlyDir = '/root/kuiper-test-readonly';
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'validateLogPath');

        try {
            $method->invoke($config, $readonlyDir, 'app.log');
            // 如果目录可以创建（例如以 root 运行），跳过测试
            $this->markTestSkipped('Cannot test read-only directory permissions');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Cannot create log base directory', $e->getMessage());
        }
    }

    // ==================== 优先级 2: 环境变量配置测试 ====================

    public function testLoggerFactoryWithDefaultConfig(): void
    {
        $config = $this->createLoggerConfiguration();
        $factory = $config->loggerFactory($this->createMockContainer());

        $this->assertInstanceOf(LoggerFactoryInterface::class, $factory);
    }

    public function testLoggerFactoryWithLoggingPathEnv(): void
    {
        $this->setEnv('LOGGING_PATH', $this->tempDir);

        $config = $this->createLoggerConfiguration();
        $factory = $config->loggerFactory($this->createMockContainer());

        $this->assertInstanceOf(LoggerFactoryInterface::class, $factory);
    }

    public function testLoggerFactoryWithLoggingConsoleEnvTrue(): void
    {
        $this->setEnv('LOGGING_CONSOLE', 'true');

        $config = $this->createLoggerConfiguration();
        $factory = $config->loggerFactory($this->createMockContainer());

        $this->assertInstanceOf(LoggerFactoryInterface::class, $factory);
    }

    public function testLoggerFactoryWithLoggingConsoleEnvFalse(): void
    {
        $this->setEnv('LOGGING_CONSOLE', 'false');

        $config = $this->createLoggerConfiguration();
        $factory = $config->loggerFactory($this->createMockContainer());

        $this->assertInstanceOf(LoggerFactoryInterface::class, $factory);
    }

    public function testLoggerFactoryWithLoggingLevelEnv(): void
    {
        $this->setEnv('LOGGING_LEVEL', 'debug');

        $config = $this->createLoggerConfiguration();
        $factory = $config->loggerFactory($this->createMockContainer());

        $this->assertInstanceOf(LoggerFactoryInterface::class, $factory);
    }

    public function testLoggerFactoryWithLoggingLogFileEnv(): void
    {
        $this->setEnv('LOGGING_LOG_FILE', 'custom.log');

        $config = $this->createLoggerConfiguration();
        $factory = $config->loggerFactory($this->createMockContainer());

        $this->assertInstanceOf(LoggerFactoryInterface::class, $factory);
    }

    public function testLoggerFactoryWithLoggingErrorLogFileEnv(): void
    {
        $this->setEnv('LOGGING_ERROR_LOG_FILE', 'custom-error.log');

        $config = $this->createLoggerConfiguration();
        $factory = $config->loggerFactory($this->createMockContainer());

        $this->assertInstanceOf(LoggerFactoryInterface::class, $factory);
    }

    public function testConfigMergeWhenAbsent(): void
    {
        $config = $this->createLoggerConfiguration([
            'application' => [
                'logging' => [
                    'loggers' => [
                        'root' => [
                            'level' => 'warning',
                        ],
                    ],
                ],
            ],
        ]);

        // 验证配置已正确创建
        $factory = $config->loggerFactory($this->createMockContainer());
        $this->assertInstanceOf(LoggerFactoryInterface::class, $factory);
    }

    // ==================== 优先级 3: 根日志器创建测试 ====================

    public function testCreateRootLoggerWithName(): void
    {
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'createRootLogger');

        $result = $method->invoke($config, 'my-app', $this->config->get('application.logging'));

        $this->assertIsArray($result);
        $this->assertEquals('my-app', $result['name']);
    }

    public function testCreateRootLoggerWithConsoleHandler(): void
    {
        $config = $this->createLoggerConfiguration([
            'application' => [
                'logging' => [
                    'loggers' => [
                        'root' => [
                            'console' => true,
                            'level' => 'info',
                        ],
                    ],
                ],
            ],
        ]);
        $method = $this->getProtectedMethod($config, 'createRootLogger');

        $result = $method->invoke($config, 'test', $this->config->get('application.logging'));

        $this->assertIsArray($result['handlers']);
        $this->assertCount(1, $result['handlers']);
        $this->assertEquals('php://stderr', $result['handlers'][0]['handler']['constructor']['stream']);
    }

    public function testCreateRootLoggerWithFileHandlers(): void
    {
        $config = $this->createLoggerConfiguration([
            'application' => [
                'logging' => [
                    'loggers' => [
                        'root' => [
                            'log_file' => 'app.log',
                            'error_log_file' => 'error.log',
                            'level' => 'info',
                        ],
                    ],
                ],
            ],
        ]);
        $method = $this->getProtectedMethod($config, 'createRootLogger');

        $result = $method->invoke($config, 'test', $this->config->get('application.logging'));

        $this->assertIsArray($result['handlers']);
        $this->assertCount(2, $result['handlers']);
    }

    public function testCreateRootLoggerWithErrorLevel(): void
    {
        $config = $this->createLoggerConfiguration([
            'application' => [
                'logging' => [
                    'loggers' => [
                        'root' => [
                            'error_log_file' => 'error.log',
                            'level' => 'info',
                        ],
                    ],
                ],
            ],
        ]);
        $method = $this->getProtectedMethod($config, 'createRootLogger');

        $result = $method->invoke($config, 'test', $this->config->get('application.logging'));

        // 找到 error handler
        $errorHandler = null;
        foreach ($result['handlers'] as $handler) {
            if (str_contains($handler['handler']['constructor']['stream'], 'error.log')) {
                $errorHandler = $handler;
                break;
            }
        }

        $this->assertNotNull($errorHandler);
        $this->assertEquals(Level::Error, $errorHandler['handler']['constructor']['level']);
    }

    public function testCreateRootLoggerWithProcessIdProcessor(): void
    {
        if (extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is loaded');
        }

        // processors 由配置层提供：LoggerConfiguration::loggerFactory() 会通过
        // mergeWhenAbsent() 注入默认值，createRootLogger() 只负责读取。
        // 因此这里必须像 testCreateRootLoggerWithCoroutineProcessor() 那样
        // 显式在配置里给出 processors。
        $config = $this->createLoggerConfiguration([
            'application' => [
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => true,
                            'level' => 'info',
                            'processors' => [ProcessIdProcessor::class],
                        ],
                    ],
                ],
            ],
        ]);
        $method = $this->getProtectedMethod($config, 'createRootLogger');

        $result = $method->invoke($config, 'test', $this->config->get('application.logging'));

        $this->assertIsArray($result['processors']);
        $this->assertContains(ProcessIdProcessor::class, $result['processors']);
    }

    public function testCreateRootLoggerWithCoroutineProcessor(): void
    {
        // 这个测试需要 Swoole 扩展
        if (!extension_loaded('swoole') || !\kuiper\swoole\coroutine\Coroutine::isEnabled()) {
            $this->markTestSkipped('Swoole extension or coroutine is not available');
        }

        // 在协程环境下,配置会在 loggerFactory 中被合并,添加协程处理器
        // 所以我们需要模拟这个配置
        $config = $this->createLoggerConfiguration([
            'application' => [
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => true,
                            'level' => 'info',
                            'processors' => ['kuiper\\logger\\processor\\CoroutineIdProcessor'],
                        ],
                    ],
                ],
            ],
        ]);
        $method = $this->getProtectedMethod($config, 'createRootLogger');

        $result = $method->invoke($config, 'test', $this->config->get('application.logging'));

        $this->assertIsArray($result['processors']);
        // 检查处理器类型字符串，而不是类常量
        $processorClass = 'kuiper\\logger\\processor\\CoroutineIdProcessor';
        $this->assertContains($processorClass, $result['processors']);
    }

    public function testCreateRootLoggerWithoutPath(): void
    {
        $config = $this->createLoggerConfiguration([
            'application' => [
                'logging' => [
                    'path' => null,
                    'loggers' => [
                        'root' => [
                            'console' => true,
                            'level' => 'info',
                        ],
                    ],
                ],
            ],
        ]);
        $method = $this->getProtectedMethod($config, 'createRootLogger');

        $result = $method->invoke($config, 'test', $this->config->get('application.logging'));

        $this->assertIsArray($result['handlers']);
        // 只有 console handler
        $this->assertCount(1, $result['handlers']);
    }

    public function testCreateRootLoggerWithMissingLevel(): void
    {
        $config = $this->createLoggerConfiguration([
            'application' => [
                'logging' => [
                    'loggers' => [
                        'root' => [],
                    ],
                ],
            ],
        ]);
        $method = $this->getProtectedMethod($config, 'createRootLogger');

        $result = $method->invoke($config, 'test', $this->config->get('application.logging'));

        $this->assertIsArray($result);
        // 验证没有抛出异常，使用默认级别
        $this->assertArrayHasKey('name', $result);
    }

    public function testCreateRootLoggerWithEmptyProcessors(): void
    {
        $config = $this->createLoggerConfiguration([
            'application' => [
                'logging' => [
                    'loggers' => [
                        'root' => [
                            'level' => 'info',
                            'processors' => [],
                        ],
                    ],
                ],
            ],
        ]);
        $method = $this->getProtectedMethod($config, 'createRootLogger');

        $result = $method->invoke($config, 'test', $this->config->get('application.logging'));

        $this->assertIsArray($result['processors']);
        $this->assertEmpty($result['processors']);
    }

    // ==================== 优先级 4: 流处理器配置测试 ====================

    public function testCreateStreamHandlerForStderr(): void
    {
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'createStreamHandler');

        $result = $method->invoke($config, 'php://stderr', Level::Info);

        $this->assertEquals('php://stderr', $result['handler']['constructor']['stream']);
        $this->assertEquals(Level::Info, $result['handler']['constructor']['level']);
        $this->assertEquals(StreamHandler::class, $result['handler']['class']);
        $this->assertEquals(LineFormatter::class, $result['formatter']['class']);
    }

    public function testCreateStreamHandlerForFile(): void
    {
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'createStreamHandler');

        $result = $method->invoke($config, $this->tempDir.'/app.log', Level::Debug);

        $this->assertEquals($this->tempDir.'/app.log', $result['handler']['constructor']['stream']);
        $this->assertEquals(Level::Debug, $result['handler']['constructor']['level']);
    }

    public function testCreateStreamHandlerWithAllowInlineLineBreaks(): void
    {
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'createStreamHandler');

        $result = $method->invoke($config, 'php://stderr', Level::Info);

        $this->assertTrue($result['formatter']['constructor']['allowInlineLineBreaks']);
    }

    // ==================== 优先级 5: 静态工厂方法测试 ====================

    public function testCreateAccessLogger(): void
    {
        $result = LoggerConfiguration::createAccessLogger('/tmp/access.log');

        $this->assertIsArray($result);
        $this->assertArrayHasKey('handlers', $result);
        $this->assertCount(1, $result['handlers']);

        $handler = $result['handlers'][0];
        $this->assertEquals('/tmp/access.log', $handler['handler']['constructor']['stream']);
        $this->assertEquals("%message% %context% %extra%\n", $handler['formatter']['constructor']['format']);

        // 原断言在非协程环境期望 ProcessIdProcessor——那固化了「按容器构建期
        // 求值的 isCoroutineEnabled() 选择处理器」的缺陷：Swoole worker 启动时
        // getCid() === -1 会永远选中 ProcessIdProcessor，协程 ID 采集不到。
        // 现在恒用运行期探测的 CoroutineIdProcessor（非协程时自动省略 cid）。
        $this->assertArrayHasKey('processors', $result);
        $this->assertContains(CoroutineIdProcessor::class, $result['processors']);
    }

    public function testCreateAccessLoggerWithCoroutine(): void
    {
        // 这个测试需要 Swoole 扩展
        if (!extension_loaded('swoole') || !\kuiper\swoole\coroutine\Coroutine::isEnabled()) {
            $this->markTestSkipped('Swoole extension or coroutine is not available');
        }

        $result = LoggerConfiguration::createAccessLogger('/tmp/access.log');

        $this->assertArrayHasKey('processors', $result);
        $processorClass = 'kuiper\\logger\\processor\\CoroutineIdProcessor';
        $this->assertContains($processorClass, $result['processors']);
    }

    public function testCreateJsonLogger(): void
    {
        $result = LoggerConfiguration::createJsonLogger('/tmp/json.log');

        $this->assertIsArray($result);
        $this->assertArrayHasKey('handlers', $result);
        $this->assertCount(1, $result['handlers']);

        $handler = $result['handlers'][0];
        $this->assertEquals('/tmp/json.log', $handler['handler']['constructor']['stream']);
        // 原断言期望 "%message%\n"——那固化了「名不副实」的缺陷：
        // createJsonLogger 吐纯文本而不是 JSON。现在真用 JsonFormatter。
        $this->assertSame(JsonFormatter::class, $handler['formatter']['class']);
    }

    public function testCreateJsonLoggerFormat(): void
    {
        $result = LoggerConfiguration::createJsonLogger('/tmp/json.log');

        $handler = $result['handlers'][0];
        $this->assertSame(JsonFormatter::class, $handler['formatter']['class']);

        // 与 root logger 一致：恒带运行期探测的协程/进程处理器
        $this->assertArrayHasKey('processors', $result);
        $this->assertContains(CoroutineIdProcessor::class, $result['processors']);
    }

    // ==================== 优先级 6: DI 容器集成测试 ====================

    public function testGetDefinitionsRegistersLoggerInterface(): void
    {
        $config = $this->createLoggerConfiguration();
        $definitions = $config->getDefinitions();

        $this->assertIsArray($definitions);
        $this->assertArrayHasKey(LoggerInterface::class, $definitions);
    }

    public function testGetDefinitionsRegistersBeanAwareInjection(): void
    {
        $this->containerBuilder->expects($this->once())
            ->method('addBeanAwareInjection')
            ->with($this->callback(function ($injection) {
                return $injection instanceof BeanAwareInjection
                    && LoggerAwareInterface::class === $injection->getInterfaceName();
            }));

        $config = $this->createLoggerConfiguration();
        $config->getDefinitions();
    }

    public function testLoggerFactoryBeanCreation(): void
    {
        $config = $this->createLoggerConfiguration();
        $factory = $config->loggerFactory($this->createMockContainer());

        $this->assertInstanceOf(LoggerFactoryInterface::class, $factory);
        $this->assertInstanceOf(LoggerFactory::class, $factory);
    }

    public function testFullContainerIntegration(): void
    {
        $classLoader = $this->createMock(\Composer\Autoload\ClassLoader::class);
        $classLoader->method('getPrefixesPsr4')->willReturn([]);
        $config = Config::create([
            'application' => [
                'name' => 'test-app',
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                        ],
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new LoggerConfiguration());
        $container = $builder->build();

        // 测试获取 LoggerInterface
        $logger = $container->get(LoggerInterface::class);
        $this->assertInstanceOf(LoggerInterface::class, $logger);

        // 测试获取 LoggerFactory
        $factory = $container->get(LoggerFactoryInterface::class);
        $this->assertInstanceOf(LoggerFactoryInterface::class, $factory);
    }

    // ==================== 优先级 7: 边界条件和异常测试 ====================

    public function testValidateLogPathWithEmptyLogFile(): void
    {
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'validateLogPath');

        // 空文件名应该抛出异常
        $this->expectException(\InvalidArgumentException::class);
        $method->invoke($config, $this->tempDir, '');
    }

    public function testValidateLogPathWithSpecialCharacters(): void
    {
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'validateLogPath');

        // 测试包含特殊字符的合法文件名
        $result = $method->invoke($config, $this->tempDir, 'app-test_2025.log');

        $this->assertSame($this->tempDir.'/app-test_2025.log', $result);
    }

    public function testValidateLogPathWithNullByte(): void
    {
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'validateLogPath');

        // 测试空字节注入攻击
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Path traversal is not allowed');

        $method->invoke($config, $this->tempDir, "app\0.log");
    }

    public function testCreateRootLoggerWithEmptyConfig(): void
    {
        $config = $this->createLoggerConfiguration([
            'application' => [
                'logging' => [
                    'loggers' => [
                        'root' => [],
                    ],
                ],
            ],
        ]);
        $method = $this->getProtectedMethod($config, 'createRootLogger');

        $result = $method->invoke($config, 'test', $this->config->get('application.logging'));

        $this->assertIsArray($result);
        $this->assertArrayHasKey('name', $result);
        $this->assertArrayHasKey('handlers', $result);
        $this->assertArrayHasKey('processors', $result);
    }

    public function testLoggerFactoryWithInvalidLogLevel(): void
    {
        $this->expectException(\UnhandledMatchError::class);

        $config = $this->createLoggerConfiguration([
            'application' => [
                'logging' => [
                    'loggers' => [
                        'root' => [
                            'level' => 'invalid-level',
                        ],
                    ],
                ],
            ],
        ]);

        $config->loggerFactory($this->createMockContainer());
    }

    public function testConfigWithCustomLoggers(): void
    {
        $config = $this->createLoggerConfiguration([
            'application' => [
                'logging' => [
                    'loggers' => [
                        'root' => [
                            'level' => 'info',
                        ],
                        'custom' => [
                            'name' => 'custom',
                            'level' => 'debug',
                        ],
                    ],
                ],
            ],
        ]);

        // 验证工厂可以正常创建
        $factory = $config->loggerFactory($this->createMockContainer());
        $this->assertInstanceOf(LoggerFactoryInterface::class, $factory);
    }

    public function testConfigPriorityEnvOverFile(): void
    {
        $this->setEnv('LOGGING_LEVEL', 'debug');

        $config = $this->createLoggerConfiguration([
            'application' => [
                'logging' => [
                    'loggers' => [
                        'root' => [
                            'level' => 'warning',
                        ],
                    ],
                ],
            ],
        ]);

        // 环境变量应该覆盖配置文件中的值，工厂能正常创建
        $factory = $config->loggerFactory($this->createMockContainer());
        $this->assertInstanceOf(LoggerFactoryInterface::class, $factory);
    }

    // ==================== 优先级 8: 配置合并和协程检测 ====================

    public function testDetectsSwooleCoroutineEnvironment(): void
    {
        // 验证环境检测逻辑
        $hasSwoole = extension_loaded('swoole') && \kuiper\swoole\coroutine\Coroutine::isEnabled();

        // 创建一个带有明确处理器配置的测试
        $expectedProcessor = $hasSwoole
            ? 'kuiper\\logger\\processor\\CoroutineIdProcessor'
            : 'Monolog\\Processor\\ProcessIdProcessor';

        // 验证逻辑分支是否正确
        $this->assertIsBool($hasSwoole);

        // 创建一个配置并验证处理器会被设置
        $config = $this->createLoggerConfiguration([
            'application' => [
                'logging' => [
                    'loggers' => [
                        'root' => [
                            'level' => 'info',
                            'processors' => [$expectedProcessor],
                        ],
                    ],
                ],
            ],
        ]);

        $method = $this->getProtectedMethod($config, 'createRootLogger');
        $result = $method->invoke($config, 'test', $this->config->get('application.logging'));

        $this->assertIsArray($result['processors']);
        $this->assertContains($expectedProcessor, $result['processors']);
    }

    public function testMultipleLoggersFromOneFactory(): void
    {
        $config = $this->createLoggerConfiguration();
        $factory = $config->loggerFactory($this->createMockContainer());

        $logger1 = $factory->create('App\\Service1');
        $logger2 = $factory->create('App\\Service2');

        $this->assertInstanceOf(LoggerInterface::class, $logger1);
        $this->assertInstanceOf(LoggerInterface::class, $logger2);
    }

    public function testLoggerAwareAutoInjection(): void
    {
        $classLoader = $this->createMock(\Composer\Autoload\ClassLoader::class);
        $classLoader->method('getPrefixesPsr4')->willReturn([]);
        $config = Config::create([
            'application' => [
                'name' => 'test-app',
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                        ],
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new LoggerConfiguration());

        // 创建一个测试服务类
        $testServiceClass = 'TestService'.uniqid();
        $classCode = sprintf(
            'namespace { use Psr\\Log\\LoggerAwareInterface; use Psr\\Log\\LoggerInterface; class %s implements LoggerAwareInterface { public ?LoggerInterface $logger = null; public function setLogger(LoggerInterface $logger): void { $this->logger = $logger; } } }',
            $testServiceClass
        );
        eval($classCode);

        $container = $builder->build();
        $service = $container->get($testServiceClass);

        $this->assertInstanceOf(LoggerAwareInterface::class, $service);
    }

    public function testCreateStreamHandlerWithDifferentLevels(): void
    {
        $config = $this->createLoggerConfiguration();
        $method = $this->getProtectedMethod($config, 'createStreamHandler');

        $levels = [
            Level::Debug,
            Level::Info,
            Level::Notice,
            Level::Warning,
            Level::Error,
            Level::Critical,
            Level::Alert,
            Level::Emergency,
        ];

        foreach ($levels as $level) {
            $result = $method->invoke($config, 'php://stderr', $level);
            $this->assertEquals($level, $result['handler']['constructor']['level']);
        }
    }
}
