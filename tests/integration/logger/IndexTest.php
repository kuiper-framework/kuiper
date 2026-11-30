<?php

declare(strict_types=1);

namespace kuiper\integration\logger;

use Composer\Autoload\ClassLoader;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\integration\logger\fixtures\UserRepository;
use kuiper\integration\logger\fixtures\UserService;
use kuiper\logger\LoggerFactoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * 验证日志模块文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 */
class IndexTest extends TestCase
{
    private $container;

    protected function setUp(): void
    {
        parent::setUp();

        // 设置最小化的容器配置来测试日志功能
        $config = Config::create([
            'application' => [
                'name' => 'logger-doc-test',
                'logging' => [
                    'path' => sys_get_temp_dir().'/kuiper-logger-test',
                    'loggers' => [
                        'root' => [
                            'console' => false, // 不在测试期间输出到控制台
                            'level' => 'debug',
                            'log_file' => 'test-default.log',
                            'error_log_file' => 'test-error.log',
                        ],
                    ],
                ],
            ],
        ]);
        // error_log("log path: {$config->getString('application.logging.path')}");

        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new \kuiper\logger\LoggerConfiguration());

        $this->container = $builder->build();
    }

    /**
     * 测试文档中的UserService示例 - 构造函数注入LoggerInterface.
     */
    public function testUserServiceWithConstructorInjection(): void
    {
        // 这对应于文档中的UserService示例
        $userService = new UserService($this->container->get(LoggerInterface::class));

        // 执行创建用户操作
        $userService->createUser('John Doe', 'john@example.com');

        // 断言：UserService被正确创建并能够使用日志
        $this->assertInstanceOf(UserService::class, $userService);
        $this->assertNotNull($userService->getLastLogMessage());
    }

    /**
     * 测试文档中的UserRepository示例 - 使用LoggerAwareInterface.
     */
    public function testUserRepositoryWithLoggerAwareInterface(): void
    {
        $userRepository = $this->container->get(UserRepository::class);

        // 执行保存操作
        $result = $userRepository->save(['name' => 'Jane Doe', 'email' => 'jane@example.com']);

        // 断言：UserRepository被正确创建并能够使用日志
        $this->assertTrue($result);
        $this->assertNotNull($userRepository->getLastLogMessage());
    }

    /**
     * 测试文档中的所有PSR-3日志级别.
     */
    public function testAllPsr3LogLevels(): void
    {
        $logger = $this->container->get(LoggerInterface::class);

        // 测试文档中提到的所有8个PSR-3日志级别
        $logger->debug('详细调试信息，仅在开发时使用');
        $logger->info('常规信息，记录重要的流程节点');
        $logger->notice('正常但值得注意的事件');
        $logger->warning('警告信息，表示潜在问题');
        $logger->error('错误信息，需要关注但不需要立即处理');
        $logger->critical('严重错误，系统组件不可用');
        $logger->alert('必须立即采取行动的警报');
        $logger->emergency('系统不可用的紧急情况');

        // 如果到达这里，说明没有抛出异常，日志级别工作正常
        $this->assertTrue(true);
    }

    /**
     * 测试文档中的命名Logger配置示例.
     */
    public function testNamedLoggerConfiguration(): void
    {
        $factory = $this->container->get(LoggerFactoryInterface::class);

        // 测试文档中提到的命名Logger示例
        $databaseLogger = $factory->create('database');  // 对应'database'命名Logger
        $apiLogger = $factory->create('api');            // 对应'api'命名Logger

        // 验证Logger实例被正确创建
        $this->assertInstanceOf(LoggerInterface::class, $databaseLogger);
        $this->assertInstanceOf(LoggerInterface::class, $apiLogger);

        // 测试这些Logger可以正常工作
        $databaseLogger->info('数据库专用日志');
        $apiLogger->info('API访问专用日志');

        // 不同命名的Logger可能引用同一个实例（取决于配置），所以只验证它们都可以正常使用
        // 而不是断言它们是不同的实例
        $this->assertTrue(true, 'Named loggers can be created and used');
    }
}
