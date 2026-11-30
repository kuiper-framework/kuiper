<?php

declare(strict_types=1);

namespace kuiper\integration\logger;

use Composer\Autoload\ClassLoader;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\logger\LoggerFactoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * 验证日志配置文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 */
class ConfigurationTest extends TestCase
{
    private ?ClassLoader $classLoader = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classLoader = new ClassLoader();
    }

    /**
     * 测试基本日志配置.
     */
    public function testBasicLoggingConfiguration(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir().'/kuiper-logger-test',
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                            'log_file' => 'test.log',
                            'error_log_file' => 'error.log',
                        ],
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $container = $builder->build();

        // 验证 LoggerFactory 已创建
        $loggerFactory = $container->get(LoggerFactoryInterface::class);
        $this->assertInstanceOf(LoggerFactoryInterface::class, $loggerFactory);

        // 验证 LoggerInterface 可用
        $logger = $container->get(LoggerInterface::class);
        $this->assertInstanceOf(LoggerInterface::class, $logger);
    }

    /**
     * 测试多日志器配置.
     */
    public function testMultipleLoggersConfiguration(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir().'/kuiper-logger-test-multi',
                    'loggers' => [
                        'root' => [
                            'console' => true,
                            'level' => 'info',
                            'log_file' => 'app.log',
                            'error_log_file' => 'error.log',
                        ],
                        'database' => [
                            'level' => 'debug',
                            'file' => 'database.log',
                        ],
                        'api' => [
                            'level' => 'info',
                            'file' => 'api.log',
                        ],
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $container = $builder->build();

        $loggerFactory = $container->get(LoggerFactoryInterface::class);
        $this->assertInstanceOf(LoggerFactoryInterface::class, $loggerFactory);

        // 验证可以创建日志器
        $rootLogger = $loggerFactory->create('root');
        $this->assertInstanceOf(LoggerInterface::class, $rootLogger);
    }

    /**
     * 测试日志级别层次配置.
     */
    public function testHierarchicalLevelConfiguration(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir().'/kuiper-logger-test-level',
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                            'log_file' => 'app.log',
                        ],
                    ],
                    'level' => [
                        'App\\' => 'info',
                        'App\\Service\\' => 'debug',
                        'App\\Service\\Database\\' => 'notice',
                        'App\\Controller\\' => 'warning',
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $container = $builder->build();

        $loggerFactory = $container->get(LoggerFactoryInterface::class);
        $this->assertInstanceOf(LoggerFactoryInterface::class, $loggerFactory);

        // 验证可以创建带命名空间的日志器
        $logger = $loggerFactory->create('App\\Service\\Database\\UserRepository');
        $this->assertInstanceOf(LoggerInterface::class, $logger);
    }

    /**
     * 测试日志器分配配置.
     */
    public function testLoggerAssignmentConfiguration(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir().'/kuiper-logger-test-assign',
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'info',
                            'log_file' => 'app.log',
                        ],
                        'database' => [
                            'level' => 'debug',
                            'file' => 'database.log',
                        ],
                        'api' => [
                            'level' => 'info',
                            'file' => 'api.log',
                        ],
                    ],
                    'logger' => [
                        'App\\Service\\Database\\' => 'database',
                        'App\\Controller\\Api\\' => 'api',
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $container = $builder->build();

        $loggerFactory = $container->get(LoggerFactoryInterface::class);
        $this->assertInstanceOf(LoggerFactoryInterface::class, $loggerFactory);
    }

    /**
     * 测试开发环境配置.
     */
    public function testDevelopmentConfiguration(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir().'/kuiper-logger-test-dev',
                    'loggers' => [
                        'root' => [
                            'console' => true,
                            'level' => 'debug',
                            'log_file' => 'dev.log',
                            'error_log_file' => 'error.log',
                        ],
                    ],
                    'level' => [
                        'App\\' => 'debug',
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $container = $builder->build();

        $loggerFactory = $container->get(LoggerFactoryInterface::class);
        $this->assertInstanceOf(LoggerFactoryInterface::class, $loggerFactory);

        $logger = $container->get(LoggerInterface::class);
        $this->assertInstanceOf(LoggerInterface::class, $logger);
    }

    /**
     * 测试生产环境配置.
     */
    public function testProductionConfiguration(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir().'/kuiper-logger-test-prod',
                    'loggers' => [
                        'root' => [
                            'console' => false,
                            'level' => 'warning',
                            'log_file' => 'app.log',
                            'error_log_file' => 'error.log',
                        ],
                        'database' => [
                            'level' => 'notice',
                            'file' => 'database.log',
                        ],
                        'api' => [
                            'level' => 'info',
                            'file' => 'api.log',
                        ],
                    ],
                    'level' => [
                        'GuzzleHttp\\' => 'error',
                        'App\\' => 'info',
                    ],
                    'logger' => [
                        'App\\Service\\Database\\' => 'database',
                        'App\\Controller\\Api\\' => 'api',
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $container = $builder->build();

        $loggerFactory = $container->get(LoggerFactoryInterface::class);
        $this->assertInstanceOf(LoggerFactoryInterface::class, $loggerFactory);
    }

    /**
     * 测试 LoggerFactory 创建特定命名空间的日志器.
     */
    public function testLoggerFactoryCreatesNamespacedLogger(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir().'/kuiper-logger-test-ns',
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

        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $container = $builder->build();

        $loggerFactory = $container->get(LoggerFactoryInterface::class);

        // 使用类名创建日志器
        $logger = $loggerFactory->create('App\\Service\\Database\\ConnectionService');
        $this->assertInstanceOf(LoggerInterface::class, $logger);
    }
}
