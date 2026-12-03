<?php

declare(strict_types=1);

namespace kuiper\logger;

use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class LoggerIntegrationTest extends TestCase
{
    private string $tempDir;

    private string $logFile;

    private string $errorLogFile;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/kuiper-logger-integration-test-'.uniqid();
        mkdir($this->tempDir, 0777, true);
        $this->logFile = $this->tempDir.'/app.log';
        $this->errorLogFile = $this->tempDir.'/error.log';
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $files = array_filter(glob($this->tempDir.'/*'), 'is_file');
            foreach ($files as $file) {
                unlink($file);
            }
            rmdir($this->tempDir);
        }
    }

    public function testContainerBuildWithLoggerConfiguration(): void
    {
        // 创建配置
        $config = Config::create([
            'application' => [
                'name' => 'test-app',
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                            'log_file' => 'app.log',
                            'error_log_file' => 'error.log',
                        ],
                    ],
                ],
            ],
        ]);

        // 构建容器
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new LoggerConfiguration());

        $container = $builder->build();

        // 验证容器可以创建 LoggerFactory
        $this->assertTrue($container->has(LoggerFactoryInterface::class));
        $factory = $container->get(LoggerFactoryInterface::class);
        $this->assertInstanceOf(LoggerFactoryInterface::class, $factory);
    }

    public function testGetLoggerFromContainerAndWriteInfoLog(): void
    {
        // 创建配置
        $config = Config::create([
            'application' => [
                'name' => 'test-app',
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                            'log_file' => 'app.log',
                            'error_log_file' => 'error.log',
                        ],
                    ],
                ],
            ],
        ]);

        // 构建容器
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new LoggerConfiguration());

        $container = $builder->build();

        // 从容器获取 Logger
        $logger = $container->get(LoggerInterface::class);
        $this->assertInstanceOf(LoggerInterface::class, $logger);

        // 写入 info 日志
        $testMessage = 'Test info message '.uniqid();
        $logger->info($testMessage);

        // 验证日志文件已创建并包含消息
        $this->assertFileExists($this->logFile);
        $logContent = file_get_contents($this->logFile);
        $this->assertStringContainsString($testMessage, $logContent);
        $this->assertStringContainsString('INFO', $logContent);
    }

    public function testGetLoggerFromContainerAndWriteErrorLog(): void
    {
        // 创建配置
        $config = Config::create([
            'application' => [
                'name' => 'test-app',
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                            'log_file' => 'app.log',
                            'error_log_file' => 'error.log',
                        ],
                    ],
                ],
            ],
        ]);

        // 构建容器
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new LoggerConfiguration());

        $container = $builder->build();

        // 从容器获取 Logger
        $logger = $container->get(LoggerInterface::class);
        $this->assertInstanceOf(LoggerInterface::class, $logger);

        // 写入 error 日志
        $testMessage = 'Test error message '.uniqid();
        $logger->error($testMessage, [
            'context_key' => 'context_value',
            'user_id' => 12345,
        ]);

        // 验证日志文件已创建并包含消息
        $this->assertFileExists($this->errorLogFile);
        $errorLogContent = file_get_contents($this->errorLogFile);
        $this->assertStringContainsString($testMessage, $errorLogContent);
        $this->assertStringContainsString('ERROR', $errorLogContent);
        $this->assertStringContainsString('context_key', $errorLogContent);
        $this->assertStringContainsString('context_value', $errorLogContent);
    }

    public function testLoggerWritesToBothFiles(): void
    {
        // 创建配置
        $config = Config::create([
            'application' => [
                'name' => 'test-app',
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                            'log_file' => 'app.log',
                            'error_log_file' => 'error.log',
                        ],
                    ],
                ],
            ],
        ]);

        // 构建容器
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new LoggerConfiguration());

        $container = $builder->build();

        // 从容器获取 Logger
        $logger = $container->get(LoggerInterface::class);

        // 写入不同级别的日志
        $infoMessage = 'Info message '.uniqid();
        $errorMessage = 'Error message '.uniqid();

        $logger->info($infoMessage);
        $logger->error($errorMessage);

        // 验证 app.log 包含 info 和 error
        $this->assertFileExists($this->logFile);
        $appLogContent = file_get_contents($this->logFile);
        $this->assertStringContainsString($infoMessage, $appLogContent);
        $this->assertStringContainsString($errorMessage, $appLogContent);

        // 验证 error.log 只包含 error
        $this->assertFileExists($this->errorLogFile);
        $errorLogContent = file_get_contents($this->errorLogFile);
        $this->assertStringNotContainsString($infoMessage, $errorLogContent);
        $this->assertStringContainsString($errorMessage, $errorLogContent);
    }

    public function testLoggerRespectsLogLevel(): void
    {
        // 创建配置 - 设置为 warning 级别
        $config = Config::create([
            'application' => [
                'name' => 'test-app',
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'warning',
                            'log_file' => 'app.log',
                        ],
                    ],
                ],
            ],
        ]);

        // 构建容器
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new LoggerConfiguration());

        $container = $builder->build();

        // 从容器获取 Logger
        $logger = $container->get(LoggerInterface::class);

        // 写入不同级别的日志
        $debugMessage = 'Debug message '.uniqid();
        $infoMessage = 'Info message '.uniqid();
        $warningMessage = 'Warning message '.uniqid();

        $logger->debug($debugMessage);
        $logger->info($infoMessage);
        $logger->warning($warningMessage);

        // 验证只有 warning 及以上级别的日志被写入
        $this->assertFileExists($this->logFile);
        $logContent = file_get_contents($this->logFile);
        $this->assertStringNotContainsString($debugMessage, $logContent);
        $this->assertStringNotContainsString($infoMessage, $logContent);
        $this->assertStringContainsString($warningMessage, $logContent);
    }

    public function testLoggerWithCoroutineContext(): void
    {
        // 如果 Swoole 协程可用,测试协程环境下的日志
        if (!extension_loaded('swoole') || !\kuiper\swoole\coroutine\Coroutine::isEnabled()) {
            $this->markTestSkipped('Swoole coroutine is not available');
        }

        // 创建配置
        $config = Config::create([
            'application' => [
                'name' => 'test-app',
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                            'log_file' => 'app.log',
                        ],
                    ],
                ],
            ],
        ]);

        // 构建容器
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new LoggerConfiguration());

        $container = $builder->build();

        // 从容器获取 Logger
        $logger = $container->get(LoggerInterface::class);

        // 写入日志
        $testMessage = 'Coroutine test message '.uniqid();
        $logger->info($testMessage);

        // 验证日志包含协程 ID
        $this->assertFileExists($this->logFile);
        $logContent = file_get_contents($this->logFile);
        $this->assertStringContainsString($testMessage, $logContent);
        // 协程环境下应该包含 cid 字段
        $this->assertStringContainsString('cid', $logContent);
    }

    public function testMultipleLoggersFromContainer(): void
    {
        // 创建配置 - 多个 logger
        $config = Config::create([
            'application' => [
                'name' => 'test-app',
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                            'log_file' => 'app.log',  // root logger 使用 log_file (由 LoggerConfiguration 处理)
                        ],
                        'database' => [
                            'name' => 'database',
                            'console' => false,
                            'level' => 'debug',
                            'file' => $this->tempDir.'/database.log',  // 其他 logger 使用完整路径的 file
                        ],
                    ],
                    'logger' => [
                        'App\\Database\\' => 'database',
                    ],
                ],
            ],
        ]);

        // 构建容器
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new LoggerConfiguration());

        $container = $builder->build();

        // 获取 LoggerFactory
        $factory = $container->get(LoggerFactoryInterface::class);

        // 创建不同命名空间的 logger
        $rootLogger = $factory->create('App\\Controller\\UserController');
        $databaseLogger = $factory->create('App\\Database\\UserRepository');

        $this->assertInstanceOf(LoggerInterface::class, $rootLogger);
        $this->assertInstanceOf(LoggerInterface::class, $databaseLogger);

        // 写入日志
        $rootMessage = 'Root message '.uniqid();
        $dbMessage = 'Database message '.uniqid();

        $rootLogger->info($rootMessage);
        $databaseLogger->debug($dbMessage);

        // 验证不同的日志文件
        $this->assertFileExists($this->logFile);
        $this->assertFileExists($this->tempDir.'/database.log');

        $appLogContent = file_get_contents($this->logFile);
        $dbLogContent = file_get_contents($this->tempDir.'/database.log');

        $this->assertStringContainsString($rootMessage, $appLogContent);
        $this->assertStringContainsString($dbMessage, $dbLogContent);
    }

    public function testLoggerWithCustomProcessors(): void
    {
        // 创建配置 - 自定义处理器
        $config = Config::create([
            'application' => [
                'name' => 'test-app',
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                            'log_file' => 'app.log',
                            'processors' => [
                                'Monolog\\Processor\\ProcessIdProcessor',
                                'Monolog\\Processor\\MemoryUsageProcessor',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        // 构建容器
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new LoggerConfiguration());

        $container = $builder->build();

        // 从容器获取 Logger
        $logger = $container->get(LoggerInterface::class);

        // 写入日志
        $testMessage = 'Processor test message '.uniqid();
        $logger->info($testMessage);

        // 验证日志包含处理器添加的字段
        $this->assertFileExists($this->logFile);
        $logContent = file_get_contents($this->logFile);
        $this->assertStringContainsString($testMessage, $logContent);
        // 应该包含进程 ID (ProcessIdProcessor 添加的是 process_id 字段)
        $this->assertStringContainsString('process_id', $logContent);
        // 应该包含内存使用情况
        $this->assertStringContainsString('memory_usage', $logContent);
    }

    public function testLoggerDateFormat(): void
    {
        // 创建配置
        $config = Config::create([
            'application' => [
                'name' => 'test-app',
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                            'log_file' => 'app.log',
                        ],
                    ],
                ],
            ],
        ]);

        // 构建容器
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new LoggerConfiguration());

        $container = $builder->build();

        // 从容器获取 Logger
        $logger = $container->get(LoggerInterface::class);

        // 写入日志
        $testMessage = 'Date format test '.uniqid();
        $logger->info($testMessage);

        // 验证日志包含日期时间
        $this->assertFileExists($this->logFile);
        $logContent = file_get_contents($this->logFile);

        // 验证日志格式包含日期
        $this->assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}/', $logContent);
        $this->assertStringContainsString($testMessage, $logContent);
    }

    public function testLoggerContextFormatting(): void
    {
        // 创建配置
        $config = Config::create([
            'application' => [
                'name' => 'test-app',
                'logging' => [
                    'path' => $this->tempDir,
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                            'log_file' => 'app.log',
                        ],
                    ],
                ],
            ],
        ]);

        // 构建容器
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new LoggerConfiguration());

        $container = $builder->build();

        // 从容器获取 Logger
        $logger = $container->get(LoggerInterface::class);

        // 写入带上下文的日志
        $testMessage = 'User {username} logged in from {ip}';
        $context = [
            'username' => 'test_user',
            'ip' => '192.168.1.100',
            'user_id' => 42,
        ];
        $logger->info($testMessage, $context);

        // 验证日志格式化正确
        $this->assertFileExists($this->logFile);
        $logContent = file_get_contents($this->logFile);

        $this->assertStringContainsString('test_user', $logContent);
        $this->assertStringContainsString('192.168.1.100', $logContent);
        $this->assertStringContainsString('42', $logContent);
    }
}
