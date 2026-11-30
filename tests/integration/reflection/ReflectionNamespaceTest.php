<?php

declare(strict_types=1);

namespace kuiper\integration\reflection;

use Composer\Autoload\ClassLoader;
use kuiper\reflection\ReflectionNamespace;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * 验证 ReflectionNamespace 文档中代码示例的集成测试.
 */
class ReflectionNamespaceTest extends TestCase
{
    private ClassLoader $classLoader;

    private LoggerInterface $logger;

    protected function setUp(): void
    {
        parent::setUp();

        // 创建 ClassLoader 并注册测试 fixtures 命名空间
        $this->classLoader = new ClassLoader();
        $this->classLoader->addPsr4(
            'kuiper\\integration\\reflection\\fixtures\\',
            __DIR__.'/fixtures/'
        );
        $logger = new Logger('test');
        $logger->pushHandler(new \Monolog\Handler\ErrorLogHandler(level: Logger::DEBUG));
        $this->logger = $logger;
    }

    /**
     * 测试从 ClassLoader 创建实例.
     */
    public function testCreateFromClassLoader(): void
    {
        // 创建 ReflectionNamespace 实例
        $reflectionNs = new ReflectionNamespace($this->classLoader, logger: $this->logger);

        $this->assertInstanceOf(ReflectionNamespace::class, $reflectionNs);

        // 获取指定命名空间下的所有类
        $classes = $reflectionNs->getClasses(['kuiper\\integration\\reflection\\fixtures']);

        $this->assertIsArray($classes);
        $this->assertNotEmpty($classes);
    }

    /**
     * 测试获取类元数据.
     */
    public function testGetClassMetadata(): void
    {
        $reflectionNs = new ReflectionNamespace($this->classLoader);

        // 获取多个命名空间的类
        $classes = $reflectionNs->getClasses([
            'kuiper\\integration\\reflection\\fixtures',
        ]);

        // 验证类元数据
        $this->assertArrayHasKey('kuiper\\integration\\reflection\\fixtures\\SampleController', $classes);

        $metadata = $classes['kuiper\\integration\\reflection\\fixtures\\SampleController'];
        $this->assertNotNull($metadata->getFileName());
    }

    /**
     * 测试检查类属性 - 使用完整类名.
     */
    public function testCheckClassAttributes(): void
    {
        $reflectionNs = new ReflectionNamespace($this->classLoader);

        $classes = $reflectionNs->getClasses(['kuiper\\integration\\reflection\\fixtures']);

        // 检查 SampleController 是否有 Controller 属性（使用完整类名）
        $controllerMetadata = $classes['kuiper\\integration\\reflection\\fixtures\\SampleController'] ?? null;
        $this->assertNotNull($controllerMetadata);

        // 使用完整类名检查属性
        $this->assertTrue($controllerMetadata->hasAttribute('kuiper\\web\\attribute\\Controller'));

        // 检查 SampleService 是否有 Service 属性
        $serviceMetadata = $classes['kuiper\\integration\\reflection\\fixtures\\SampleService'] ?? null;
        $this->assertNotNull($serviceMetadata);
        $this->assertTrue($serviceMetadata->hasAttribute('kuiper\\di\\attribute\\Service'));
    }

    /**
     * 测试获取类的属性列表.
     */
    public function testGetClassAttributes(): void
    {
        $reflectionNs = new ReflectionNamespace($this->classLoader);

        $classes = $reflectionNs->getClasses(['kuiper\\integration\\reflection\\fixtures']);

        $metadata = $classes['kuiper\\integration\\reflection\\fixtures\\SampleController'];
        $attributes = $metadata->getAttributes();

        $this->assertIsArray($attributes);
        $this->assertNotEmpty($attributes);

        // 检查属性名称
        $attributeNames = array_map(fn ($attr) => $attr->getName(), $attributes);
        $this->assertContains('kuiper\\web\\attribute\\Controller', $attributeNames);
    }

    /**
     * 测试手动注册命名空间目录.
     */
    public function testRegisterNamespace(): void
    {
        $reflectionNs = new ReflectionNamespace($this->classLoader);

        // 手动注册额外的命名空间目录
        $result = $reflectionNs->register('Test\\Namespace', __DIR__.'/fixtures');

        // 验证链式调用返回自身
        $this->assertSame($reflectionNs, $result);
    }

    /**
     * 测试本地内存缓存（同一请求内缓存）.
     */
    public function testLocalMemoryCache(): void
    {
        $reflectionNs = new ReflectionNamespace($this->classLoader);

        // 第一次调用
        $start1 = microtime(true);
        $classes1 = $reflectionNs->getClasses(['kuiper\\integration\\reflection\\fixtures']);
        $time1 = microtime(true) - $start1;

        // 第二次调用应该使用缓存（更快）
        $start2 = microtime(true);
        $classes2 = $reflectionNs->getClasses(['kuiper\\integration\\reflection\\fixtures']);
        $time2 = microtime(true) - $start2;

        // 两次结果应该相同
        $this->assertEquals(array_keys($classes1), array_keys($classes2));

        // 缓存调用应该更快（或至少不更慢）
        $this->assertLessThanOrEqual($time1 * 2, $time2);
    }

    /**
     * 测试批量获取多个命名空间.
     */
    public function testBatchGetClasses(): void
    {
        $reflectionNs = new ReflectionNamespace($this->classLoader);

        // 批量获取多个命名空间
        $classes = $reflectionNs->getClasses([
            'kuiper\\integration\\reflection\\fixtures',
        ]);

        // 验证获取到类
        $this->assertNotEmpty($classes);
        $this->assertArrayHasKey('kuiper\\integration\\reflection\\fixtures\\SampleController', $classes);
        $this->assertArrayHasKey('kuiper\\integration\\reflection\\fixtures\\SampleService', $classes);
    }

    /**
     * 测试扫描控制器命名空间示例.
     */
    public function testScanControllersExample(): void
    {
        $reflectionNs = new ReflectionNamespace($this->classLoader);

        // 获取所有控制器类
        $controllers = [];
        $classes = $reflectionNs->getClasses(['kuiper\\integration\\reflection\\fixtures']);

        foreach ($classes as $className => $metadata) {
            // 检查是否有 Controller 属性（使用完整类名）
            if ($metadata->hasAttribute('kuiper\\web\\attribute\\Controller')) {
                $controllers[] = [
                    'class' => $className,
                    'file' => $metadata->getFileName(),
                ];
            }
        }

        // 验证找到了控制器
        $this->assertNotEmpty($controllers);
        $this->assertEquals('kuiper\\integration\\reflection\\fixtures\\SampleController', $controllers[0]['class']);
    }

    /**
     * 测试类元数据的其他属性.
     */
    public function testClassMetadataProperties(): void
    {
        $reflectionNs = new ReflectionNamespace($this->classLoader);

        $classes = $reflectionNs->getClasses(['kuiper\\integration\\reflection\\fixtures']);

        $metadata = $classes['kuiper\\integration\\reflection\\fixtures\\SampleController'];

        // 验证基本属性
        $this->assertEquals('kuiper\\integration\\reflection\\fixtures\\SampleController', $metadata->getName());
        $this->assertEquals('kuiper\\integration\\reflection\\fixtures', $metadata->getNamespaceName());
        $this->assertFalse($metadata->isInterface());
        $this->assertFalse($metadata->isTrait());
        $this->assertFalse($metadata->isInterface());
        $this->assertFalse($metadata->isTrait());
        $this->assertFalse($metadata->isAbstract());

        // 验证 toReflectionClass 方法
        $reflectionClass = $metadata->toReflectionClass();
        $this->assertInstanceOf(\ReflectionClass::class, $reflectionClass);
        $this->assertEquals('kuiper\\integration\\reflection\\fixtures\\SampleController', $reflectionClass->getName());
    }

    /**
     * 测试 toArray 和 fromArray 用于缓存.
     */
    public function testMetadataSerialization(): void
    {
        $reflectionNs = new ReflectionNamespace($this->classLoader);

        $classes = $reflectionNs->getClasses(['kuiper\\integration\\reflection\\fixtures']);

        $metadata = $classes['kuiper\\integration\\reflection\\fixtures\\SampleController'];

        // 转换为数组
        $data = $metadata->toArray();

        $this->assertIsArray($data);
        $this->assertEquals('kuiper\\integration\\reflection\\fixtures\\SampleController', $data['className']);
        $this->assertEquals('kuiper\\integration\\reflection\\fixtures', $data['namespace']);

        // 从数组恢复
        $restoredMetadata = \kuiper\reflection\analysis\ClassMetadata::fromArray($data);

        $this->assertEquals($metadata->getName(), $restoredMetadata->getName());
        $this->assertEquals($metadata->getNamespaceName(), $restoredMetadata->getNamespaceName());
        $this->assertEquals($metadata->getFileName(), $restoredMetadata->getFileName());
    }
}
