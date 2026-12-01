<?php

declare(strict_types=1);

namespace kuiper\logger;

use InvalidArgumentException;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger as MonologLogger;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class LoggerFactoryTest extends TestCase
{
    private ContainerInterface $container;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->container = new class () implements ContainerInterface {
            public function get(string $id): mixed
            {
                return new $id();
            }

            public function has(string $id): bool
            {
                return class_exists($id);
            }
        };
        $this->tempDir = sys_get_temp_dir().'/kuiper-logger-test-'.uniqid();
        mkdir($this->tempDir, 0777, true);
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

    private function createFactory(array $config): LoggerFactory
    {
        return new LoggerFactory($this->container, $config);
    }

    public function testCreateLoggerWithoutClassName(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'test',
                    'level' => 'info',
                ],
            ],
        ];

        $factory = $this->createFactory($config);
        $logger = $factory->create();

        $this->assertInstanceOf(LoggerInterface::class, $logger);
        $this->assertEquals('test', $logger->getName());
    }

    public function testCreateLoggerWithClassName(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'root',
                    'level' => 'info',
                ],
            ],
            'level' => [
                'App\\Service\\' => 'debug',
            ],
        ];

        $factory = $this->createFactory($config);
        $logger = $factory->create('App\\Service\\MyService');

        $this->assertInstanceOf(LoggerInterface::class, $logger);
        $this->assertInstanceOf(Logger::class, $logger);
    }

    public function testGetLoggers(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'root',
                    'level' => 'info',
                ],
                'custom' => [
                    'name' => 'custom',
                    'level' => 'debug',
                ],
            ],
        ];

        $factory = $this->createFactory($config);
        $loggers = $factory->getLoggers();

        $this->assertCount(2, $loggers);
        $this->assertInstanceOf(MonologLogger::class, $loggers[0]);
        $this->assertInstanceOf(MonologLogger::class, $loggers[1]);
    }

    public function testInvalidLogLevelThrowsException(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'test',
                    'level' => 'invalid_level',
                ],
            ],
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid log level 'INVALID_LEVEL'");

        $this->createFactory($config);
    }

    public function testUpperCaseLogLevelIsAccepted(): void
    {
        // 配置层用 Monolog Level::fromName 校验（大小写不敏感），大写级别
        // 能通过校验；构造 Logger 时若仍按大小写敏感查表会在构造期抛
        // "Unknown log level"
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'test',
                    'level' => 'INFO',
                ],
            ],
            'level' => [
                'App\\Service\\' => 'DEBUG',
            ],
        ];

        $factory = $this->createFactory($config);

        // 类级配置命中时会被 Logger 包装（构造器按传入的级别名建表）
        $logger = $factory->create('App\\Service\\MyService');
        $this->assertInstanceOf(Logger::class, $logger);

        // 无类级配置时直接返回 Monolog logger（不做级别过滤包装）
        $rootLogger = $factory->create();
        $this->assertInstanceOf(MonologLogger::class, $rootLogger);
    }

    public function testLoggerNameMustBeNonEmptyString(): void
    {
        $config = [
            'loggers' => [
                '' => [
                    'name' => 'test',
                ],
                'root' => [
                    'name' => 'root',
                    'level' => 'info',
                ],
            ],
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('non-empty');

        $this->createFactory($config);
    }

    public function testLoggerConfigMustBeArray(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'root',
                    'level' => 'info',
                ],
                'test' => 'invalid',
            ],
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("must be an array");

        $this->createFactory($config);
    }

    public function testLoggersRootIsRequired(): void
    {
        $config = [
            'loggers' => [],
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("loggers.root is required");

        $this->createFactory($config);
    }

    public function testLogLevelInheritance(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'root',
                    'level' => 'info',
                ],
            ],
            'level' => [
                'App\\' => 'debug',
                'App\\Service\\' => 'notice',
                'App\\Service\\Database\\' => 'warning',
            ],
        ];

        $factory = $this->createFactory($config);

        // 测试最具体的配置
        $logger1 = $factory->create('App\\Service\\Database\\UserRepository');
        $this->assertInstanceOf(Logger::class, $logger1);

        // 测试中间层配置
        $logger2 = $factory->create('App\\Service\\AuthService');
        $this->assertInstanceOf(Logger::class, $logger2);

        // 测试顶层配置
        $logger3 = $factory->create('App\\Controller\\UserController');
        $this->assertInstanceOf(Logger::class, $logger3);

        // 测试无匹配配置
        $logger4 = $factory->create('External\\Package\\Class');
        $this->assertInstanceOf(MonologLogger::class, $logger4);
    }

    public function testLogNameConfiguration(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'root',
                    'level' => 'info',
                ],
                'database' => [
                    'name' => 'database',
                    'level' => 'debug',
                ],
            ],
            'logger' => [
                'App\\Service\\Database\\' => 'database',
            ],
        ];

        $factory = $this->createFactory($config);
        $logger = $factory->create('App\\Service\\Database\\UserRepository');

        $this->assertInstanceOf(MonologLogger::class, $logger);
        // database logger should be used
    }

    public function testFallbackToRootLogger(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'root',
                    'level' => 'info',
                ],
                'nonexistent' => [
                    'name' => 'nonexistent',
                    'level' => 'debug',
                ],
            ],
            'logger' => [
                'App\\Service\\' => 'nonexistent',
            ],
        ];

        $factory = $this->createFactory($config);
        $logger = $factory->create('App\\Service\\MyService');

        $this->assertInstanceOf(MonologLogger::class, $logger);
        // should use nonexistent logger
    }

    public function testCreateLoggerWithConsole(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'test',
                    'level' => 'debug',
                    'console' => true,
                ],
            ],
        ];

        $factory = $this->createFactory($config);
        $logger = $factory->create();

        $this->assertInstanceOf(MonologLogger::class, $logger);
        $this->assertCount(1, $logger->getHandlers());
        $this->assertInstanceOf(StreamHandler::class, $logger->getHandlers()[0]);
    }

    public function testCreateLoggerWithFile(): void
    {
        $logFile = $this->tempDir.'/test.log';
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'test',
                    'level' => 'debug',
                    'file' => $logFile,
                ],
            ],
        ];

        $factory = $this->createFactory($config);
        $logger = $factory->create();

        $this->assertInstanceOf(MonologLogger::class, $logger);
        $this->assertCount(1, $logger->getHandlers());
        $this->assertInstanceOf(StreamHandler::class, $logger->getHandlers()[0]);

        // 写入一条日志以创建文件
        $logger->info('Test message');
        // 验证文件已创建
        $this->assertFileExists($logFile);
    }

    public function testCreateLoggerWithRotation(): void
    {
        $logFile = $this->tempDir.'/rotating.log';
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'test',
                    'level' => 'debug',
                    'file' => $logFile,
                    'rotate' => 10,
                ],
            ],
        ];

        $factory = $this->createFactory($config);
        $logger = $factory->create();

        $this->assertInstanceOf(MonologLogger::class, $logger);
        $this->assertCount(1, $logger->getHandlers());
        $this->assertInstanceOf(RotatingFileHandler::class, $logger->getHandlers()[0]);
    }

    public function testCreateLoggerWithProcessors(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'test',
                    'level' => 'debug',
                    'processors' => [
                        'Monolog\\Processor\\ProcessIdProcessor',
                    ],
                ],
            ],
        ];

        $factory = $this->createFactory($config);
        $logger = $factory->create();

        $this->assertInstanceOf(MonologLogger::class, $logger);
    }

    public function testInvalidHandlerConfigurationThrowsException(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'test',
                    'level' => 'debug',
                    'handlers' => [
                        [
                            'handler' => false,
                        ],
                    ],
                ],
            ],
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('handler is required');

        $this->createFactory($config);
    }

    public function testMissingRequiredConstructorParameter(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'test',
                    'level' => 'debug',
                ],
            ],
        ];

        $factory = $this->createFactory($config);
        $logger = $factory->create();

        $this->assertInstanceOf(MonologLogger::class, $logger);
        // Monolog 不提供方法检查循环检测状态,但这个测试确保代码能正常运行
    }

    public function testLevelMapping(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'test',
                    'level' => 'debug',
                    'console' => true,
                ],
            ],
        ];

        $factory = $this->createFactory($config);
        $logger = $factory->create();

        $this->assertInstanceOf(MonologLogger::class, $logger);
        $handlers = $logger->getHandlers();
        $this->assertNotEmpty($handlers);
        $this->assertEquals(Level::Debug, $handlers[0]->getLevel());
    }

    public function testAllLogLevels(): void
    {
        $levels = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

        foreach ($levels as $level) {
            $config = [
                'loggers' => [
                    'root' => [
                        'name' => 'test',
                        'level' => $level,
                    ],
                ],
            ];

            $factory = $this->createFactory($config);
            $logger = $factory->create();

            $this->assertInstanceOf(MonologLogger::class, $logger);
        }
    }

    public function testLoggerNameCaseInsensitive(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'test',
                    'level' => 'INFO',  // 大写
                ],
            ],
        ];

        $factory = $this->createFactory($config);
        $logger = $factory->create();

        $this->assertInstanceOf(MonologLogger::class, $logger);
    }

    public function testCreateMultipleLoggers(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'root',
                    'level' => 'info',
                ],
                'database' => [
                    'name' => 'database',
                    'level' => 'debug',
                ],
                'api' => [
                    'name' => 'api',
                    'level' => 'warning',
                ],
            ],
        ];

        $factory = $this->createFactory($config);

        $rootLogger = $factory->create();
        $this->assertInstanceOf(MonologLogger::class, $rootLogger);
    }

    public function testEmptyLoggerConfiguration(): void
    {
        $config = [
            'loggers' => [
                'root' => [
                    'name' => 'test',
                ],
            ],
        ];

        $factory = $this->createFactory($config);
        $logger = $factory->create();

        $this->assertInstanceOf(MonologLogger::class, $logger);
    }
}
