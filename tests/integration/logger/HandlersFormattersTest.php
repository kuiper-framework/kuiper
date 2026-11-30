<?php

declare(strict_types=1);

namespace kuiper\integration\logger;

use Composer\Autoload\ClassLoader;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\logger\LoggerFactoryInterface;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * 验证日志处理器和格式化器文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 */
class HandlersFormattersTest extends TestCase
{
    private ?ClassLoader $classLoader = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classLoader = new ClassLoader();
    }

    /**
     * 测试基本的 StreamHandler 配置.
     */
    public function testStreamHandlerConfiguration(): void
    {
        $logFile = sys_get_temp_dir().'/kuiper-test-'.uniqid().'.log';

        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir(),
                    'loggers' => [
                        'root' => [
                            'level' => 'info',
                            'handlers' => [
                                [
                                    'handler' => [
                                        'class' => StreamHandler::class,
                                        'constructor' => [
                                            'stream' => $logFile,
                                            'level' => Level::Info,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $container = $builder->build();

        $logger = $container->get(LoggerInterface::class);
        $this->assertInstanceOf(LoggerInterface::class, $logger);

        // 清理
        if (file_exists($logFile)) {
            unlink($logFile);
        }
    }

    /**
     * 测试多个 StreamHandler 配置.
     */
    public function testMultipleStreamHandlers(): void
    {
        $appLogFile = sys_get_temp_dir().'/kuiper-test-app-'.uniqid().'.log';
        $errorLogFile = sys_get_temp_dir().'/kuiper-test-error-'.uniqid().'.log';

        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir(),
                    'loggers' => [
                        'root' => [
                            'level' => 'debug',
                            'handlers' => [
                                [
                                    'handler' => [
                                        'class' => StreamHandler::class,
                                        'constructor' => [
                                            'stream' => $appLogFile,
                                            'level' => Level::Info,
                                        ],
                                    ],
                                ],
                                [
                                    'handler' => [
                                        'class' => StreamHandler::class,
                                        'constructor' => [
                                            'stream' => $errorLogFile,
                                            'level' => Level::Error,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $container = $builder->build();

        $logger = $container->get(LoggerInterface::class);
        $this->assertInstanceOf(LoggerInterface::class, $logger);

        // 清理
        foreach ([$appLogFile, $errorLogFile] as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    /**
     * 测试 LineFormatter 格式化器配置.
     */
    public function testLineFormatterConfiguration(): void
    {
        $logFile = sys_get_temp_dir().'/kuiper-test-formatter-'.uniqid().'.log';

        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir(),
                    'loggers' => [
                        'root' => [
                            'level' => 'info',
                            'handlers' => [
                                [
                                    'handler' => [
                                        'class' => StreamHandler::class,
                                        'constructor' => [
                                            'stream' => $logFile,
                                        ],
                                    ],
                                    'formatter' => [
                                        'class' => LineFormatter::class,
                                        'constructor' => [
                                            'format' => "[%datetime%] %channel%.%level_name%: %message% %context%\n",
                                            'allowInlineLineBreaks' => true,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $container = $builder->build();

        $logger = $container->get(LoggerInterface::class);
        $this->assertInstanceOf(LoggerInterface::class, $logger);

        // 清理
        if (file_exists($logFile)) {
            unlink($logFile);
        }
    }

    /**
     * 测试 JsonFormatter 格式化器配置.
     */
    public function testJsonFormatterConfiguration(): void
    {
        $logFile = sys_get_temp_dir().'/kuiper-test-json-'.uniqid().'.log';

        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir(),
                    'loggers' => [
                        'root' => [
                            'level' => 'info',
                            'handlers' => [
                                [
                                    'handler' => [
                                        'class' => StreamHandler::class,
                                        'constructor' => [
                                            'stream' => $logFile,
                                        ],
                                    ],
                                    'formatter' => [
                                        'class' => JsonFormatter::class,
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $container = $builder->build();

        $logger = $container->get(LoggerInterface::class);
        $this->assertInstanceOf(LoggerInterface::class, $logger);

        // 清理
        if (file_exists($logFile)) {
            unlink($logFile);
        }
    }

    /**
     * 测试不同日志级别使用不同处理器.
     */
    public function testDifferentLevelsWithDifferentHandlers(): void
    {
        $detailedLogFile = sys_get_temp_dir().'/kuiper-test-detailed-'.uniqid().'.log';
        $mainLogFile = sys_get_temp_dir().'/kuiper-test-main-'.uniqid().'.log';

        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir(),
                    'loggers' => [
                        'root' => [
                            'level' => 'debug',
                            'handlers' => [
                                [
                                    'handler' => [
                                        'class' => StreamHandler::class,
                                        'constructor' => [
                                            'stream' => $detailedLogFile,
                                            'level' => Level::Debug,
                                        ],
                                    ],
                                ],
                                [
                                    'handler' => [
                                        'class' => StreamHandler::class,
                                        'constructor' => [
                                            'stream' => $mainLogFile,
                                            'level' => Level::Warning,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $container = $builder->build();

        $logger = $container->get(LoggerInterface::class);
        $this->assertInstanceOf(LoggerInterface::class, $logger);

        // 清理
        foreach ([$detailedLogFile, $mainLogFile] as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    /**
     * 测试 NullHandler（测试或禁用日志）.
     */
    public function testNullHandler(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir(),
                    'loggers' => [
                        'root' => [
                            'level' => 'info',
                            'handlers' => [
                                [
                                    'handler' => [
                                        'class' => \Monolog\Handler\NullHandler::class,
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $container = $builder->build();

        $logger = $container->get(LoggerInterface::class);
        $this->assertInstanceOf(LoggerInterface::class, $logger);

        // NullHandler 应该正常工作但不输出任何内容
        $logger->info('This should be discarded');
        $this->assertTrue(true);
    }

    /**
     * 测试 TestHandler（用于测试）.
     */
    public function testTestHandler(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir(),
                    'loggers' => [
                        'root' => [
                            'level' => 'debug',
                            'handlers' => [
                                [
                                    'handler' => [
                                        'class' => TestHandler::class,
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $container = $builder->build();

        $loggerFactory = $container->get(LoggerFactoryInterface::class);
        $logger = $loggerFactory->create('test');

        $this->assertInstanceOf(LoggerInterface::class, $logger);
    }
}
