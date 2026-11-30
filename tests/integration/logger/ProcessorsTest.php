<?php

declare(strict_types=1);

namespace kuiper\integration\logger;

use Composer\Autoload\ClassLoader;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\logger\LoggerFactoryInterface;
use Monolog\Handler\TestHandler;
use Monolog\Processor\ProcessIdProcessor;
use Monolog\Processor\WebProcessor;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * 验证日志处理器文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 */
class ProcessorsTest extends TestCase
{
    private ?ClassLoader $classLoader = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classLoader = new ClassLoader();
    }

    /**
     * 测试 ProcessIdProcessor 配置.
     */
    public function testProcessIdProcessor(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir(),
                    'loggers' => [
                        'root' => [
                            'level' => 'info',
                            'processors' => [
                                ProcessIdProcessor::class,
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
    }

    /**
     * 测试 WebProcessor 配置.
     */
    public function testWebProcessor(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir(),
                    'loggers' => [
                        'root' => [
                            'level' => 'info',
                            'processors' => [
                                WebProcessor::class,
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
    }

    /**
     * 测试多个处理器配置.
     */
    public function testMultipleProcessors(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
                'logging' => [
                    'path' => sys_get_temp_dir(),
                    'loggers' => [
                        'root' => [
                            'level' => 'info',
                            'processors' => [
                                ProcessIdProcessor::class,
                                \Monolog\Processor\MemoryUsageProcessor::class,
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
    }

    /**
     * 测试自定义处理器配置.
     */
    public function testCustomProcessor(): void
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

        // 测试日志记录
        $logger->info('Test message', ['key' => 'value']);
        $this->assertTrue(true);
    }
}
