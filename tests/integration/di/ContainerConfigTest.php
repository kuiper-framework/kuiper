<?php

declare(strict_types=1);

namespace kuiper\integration\di;

use Composer\Autoload\ClassLoader;
use DI\Definition\Source\DefinitionArray;
use kuiper\di\attribute\Bean;
use kuiper\di\BeanAwareInjection;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\integration\di\fixtures\container_config\TestAwareInterface;
use kuiper\integration\di\fixtures\container_config\TestConfiguration;
use kuiper\integration\di\fixtures\container_config\TestInjectable;
use kuiper\integration\di\fixtures\container_config\TestService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * 验证 DI 容器配置文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 *
 * 来源文档: docs/modules/di/container-config.md
 */
class ContainerConfigTest extends TestCase
{
    private ?ClassLoader $classLoader = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classLoader = new ClassLoader();
    }

    /**
     * 测试 ContainerBuilder 基本使用示例.
     */
    public function testContainerBuilderBasicUsage(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);

        // 创建容器构建器
        $builder = new ContainerBuilder(
            $this->classLoader,
            $config
        );

        // 配置容器
        $builder->useAutowiring(true)
            ->useAttributes(true);

        // 构建容器
        $container = $builder->build();

        $this->assertInstanceOf(ContainerInterface::class, $container);
    }

    /**
     * 测试自动装配配置.
     */
    public function testAutowiringConfiguration(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 启用自动装配
        $builder->useAutowiring(true);
        $container = $builder->build();

        $this->assertInstanceOf(ContainerInterface::class, $container);

        // 禁用自动装配
        $builder2 = new ContainerBuilder($this->classLoader, $config);
        $builder2->useAutowiring(false);
        $container2 = $builder2->build();

        $this->assertInstanceOf(ContainerInterface::class, $container2);
    }

    /**
     * 测试属性支持配置.
     */
    public function testAttributesConfiguration(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 启用属性支持
        $builder->useAttributes(true);
        $container = $builder->build();

        $this->assertInstanceOf(ContainerInterface::class, $container);

        // 禁用属性支持
        $builder2 = new ContainerBuilder($this->classLoader, $config);
        $builder2->useAttributes(false);
        $container2 = $builder2->build();

        $this->assertInstanceOf(ContainerInterface::class, $container2);
    }

    /**
     * 测试代理文件缓存配置.
     */
    public function testProxyFileCacheConfiguration(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 开发环境：不写入代理文件
        $builder->writeProxiesToFile(false);
        $container = $builder->build();

        $this->assertInstanceOf(ContainerInterface::class, $container);

        // 生产环境：写入代理文件到临时目录
        $builder2 = new ContainerBuilder($this->classLoader, $config);

        if (\PHP_VERSION_ID >= 80400) {
            // PHP >= 8.4：PHP-DI 改用原生懒加载，代理不再落盘，
            // 写代理文件的配置被 ContainerBuilder 显式拒绝
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('writeProxiesToFile() is not supported on PHP >= 8.4');

            $builder2->writeProxiesToFile(true, sys_get_temp_dir());

            return;
        }

        $tempDir = sys_get_temp_dir().'/kuiper-proxy-test-'.uniqid();
        mkdir($tempDir, 0777, true);

        $builder2->writeProxiesToFile(true, $tempDir);
        $container2 = $builder2->build();

        $this->assertInstanceOf(ContainerInterface::class, $container2);

        // 清理临时目录
        rmdir($tempDir);
    }

    /**
     * 测试组件扫描配置.
     */
    public function testComponentScanConfiguration(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 扫描单个命名空间
        $builder->componentScan(['kuiper\\']);
        $container = $builder->build();

        $this->assertInstanceOf(ContainerInterface::class, $container);
    }

    /**
     * 测试排除命名空间配置.
     */
    public function testComponentScanExclude(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 先设置扫描，再排除
        $builder->componentScan(['kuiper\\']);
        $builder->componentScanExclude('kuiper\\tests');

        $container = $builder->build();

        $this->assertInstanceOf(ContainerInterface::class, $container);
    }

    /**
     * 测试通过数组添加定义.
     */
    public function testAddDefinitionsFromArray(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 通过数组添加定义
        $builder->addDefinitions([
            'test.service' => \DI\create(TestService::class),
        ]);

        $container = $builder->build();

        $this->assertInstanceOf(ContainerInterface::class, $container);
        $testService = $container->get('test.service');
        $this->assertInstanceOf(TestService::class, $testService);
    }

    /**
     * 测试通过 DefinitionSource 添加定义.
     */
    public function testAddDefinitionsFromSource(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 通过 DefinitionSource 添加
        $source = new DefinitionArray([
            'test.service' => \DI\create(TestService::class),
        ]);

        $builder->addDefinitions($source);
        $container = $builder->build();

        $this->assertInstanceOf(ContainerInterface::class, $container);
        $testService = $container->get('test.service');
        $this->assertInstanceOf(TestService::class, $testService);
    }

    /**
     * 测试添加配置类到容器.
     */
    public function testAddConfigurationClass(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 添加配置类
        $builder->addConfiguration(new TestConfiguration());

        $container = $builder->build();

        // 验证可以从容器获取 Bean
        $testService = $container->get(TestService::class);
        $this->assertInstanceOf(TestService::class, $testService);
    }

    /**
     * 测试 BeanAwareInjection 配置.
     */
    public function testBeanAwareInjection(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 创建 BeanAwareInjection
        $injection = BeanAwareInjection::create(TestAwareInterface::class);

        $builder->addBeanAwareInjection($injection);

        // 注册测试 Bean
        $builder->addDefinitions([
            TestInjectable::class => \DI\create(TestInjectable::class),
        ]);

        $container = $builder->build();

        $this->assertInstanceOf(ContainerInterface::class, $container);
    }

    /**
     * 测试配置验证 - 成功场景.
     */
    public function testConfigurationValidationSuccess(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->addConfiguration(new TestConfiguration());

        try {
            $container = $builder->build();

            // 验证关键服务可用
            $testService = $container->get(TestService::class);

            $this->assertInstanceOf(TestService::class, $testService);
            $this->assertTrue(true, 'Container configured successfully');
        } catch (\Exception $e) {
            $this->fail('Container configuration failed: '.$e->getMessage());
        }
    }

    /**
     * 测试完整配置文件结构加载.
     */
    public function testContainerConfigFileStructure(): void
    {
        // 模拟 container.php 配置
        $containerConfig = [
            'component_scan' => [
                'kuiper\\',
            ],
            'component_scan_exclude' => [
                'kuiper\\tests',
            ],
        ];

        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 应用配置
        if (isset($containerConfig['component_scan'])) {
            $builder->componentScan($containerConfig['component_scan']);
        }

        if (isset($containerConfig['component_scan_exclude'])) {
            foreach ($containerConfig['component_scan_exclude'] as $exclude) {
                $builder->componentScanExclude($exclude);
            }
        }

        $container = $builder->build();

        $this->assertInstanceOf(ContainerInterface::class, $container);
    }
}
