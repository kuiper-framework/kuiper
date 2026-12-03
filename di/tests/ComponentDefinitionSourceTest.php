<?php

declare(strict_types=1);

namespace kuiper\di\tests;

use DI\Definition\AutowireDefinition;
use DI\Definition\Exception\InvalidAttribute;
use DI\Definition\Reference;
use kuiper\di\attribute\Component;
use kuiper\di\attribute\Service;
use kuiper\di\Component as ComponentEntity;
use kuiper\di\ComponentCollection;
use kuiper\di\ComponentDefinitionSource;
use kuiper\di\ContainerBuilder;
use kuiper\di\MetadataComponentInterface;
use kuiper\di\PureMetadataComponentInterface;
use kuiper\reflection\analysis\ClassMetadata;
use PHPUnit\Framework\TestCase;

class ComponentDefinitionSourceTest extends TestCase
{
    private ComponentDefinitionSource $source;
    private ComponentCollection $componentCollection;

    protected function setUp(): void
    {
        parent::setUp();
        ComponentCollection::clearInstance();
        $this->componentCollection = new ComponentCollection();
        $this->source = new ComponentDefinitionSource($this->componentCollection);
    }

    protected function tearDown(): void
    {
        ComponentCollection::clearInstance();
        parent::tearDown();
    }

    public function testGetDefinitionReturnsNullForNonExistent(): void
    {
        $definition = $this->source->getDefinition('NonExistentClass');
        $this->assertNull($definition);
    }

    public function testGetDefinitionsEmptyCollection(): void
    {
        $definitions = $this->source->getDefinitions();
        $this->assertIsArray($definitions);
        $this->assertEmpty($definitions);
    }

    public function testGetDefinitionsCreatesAutowireDefinition(): void
    {
        eval('namespace kuiper\\di\\tests; class TestSimpleComponent4 { public function __construct() {} }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestSimpleComponent4');
        $component = new ComponentEntity(new Component(), $classMetadata);
        $this->componentCollection->addComponent($component);

        $definitions = $this->source->getDefinitions();

        $this->assertArrayHasKey('kuiper\\di\\tests\\TestSimpleComponent4', $definitions);
        $this->assertInstanceOf(AutowireDefinition::class, $definitions['kuiper\\di\\tests\\TestSimpleComponent4']);
    }

    public function testGetDefinitionsCreatesReferenceForInterface(): void
    {
        eval('namespace kuiper\\di\\tests; interface TestComponentInterface5 { public function test(): void; }');
        eval('namespace kuiper\\di\\tests; class TestComponentImplementation5 implements TestComponentInterface5 { public function test(): void {} }');

        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestComponentImplementation5');
        $component = new ComponentEntity(new Component(), $classMetadata);
        $this->componentCollection->addComponent($component);

        $definitions = $this->source->getDefinitions();

        $this->assertArrayHasKey('kuiper\\di\\tests\\TestComponentInterface5', $definitions);
        $this->assertInstanceOf(Reference::class, $definitions['kuiper\\di\\tests\\TestComponentInterface5']);
    }

    public function testGetDefinitionsThrowsWhenTwoComponentsShareInterface(): void
    {
        // 此前后注册的组件静默覆盖接口别名，解析结果取决于扫描顺序；
        // 现在应显式抛异常并列出两个候选类
        eval('namespace kuiper\\di\\tests; interface TestAmbiguousInterface6 { public function test(): void; }');
        eval('namespace kuiper\\di\\tests; class TestAmbiguousA6 implements TestAmbiguousInterface6 { public function test(): void {} }');
        eval('namespace kuiper\\di\\tests; class TestAmbiguousB6 implements TestAmbiguousInterface6 { public function test(): void {} }');

        $this->componentCollection->addComponent(
            new ComponentEntity(new Component(), $this->createClassMetadata('kuiper\\di\\tests\\TestAmbiguousA6'))
        );
        $this->componentCollection->addComponent(
            new ComponentEntity(new Component(), $this->createClassMetadata('kuiper\\di\\tests\\TestAmbiguousB6'))
        );

        $this->expectException(InvalidAttribute::class);
        $this->expectExceptionMessage('TestAmbiguousInterface6');
        $this->source->getDefinitions();
    }

    public function testGetDefinitionsAllowsDuplicateComponentOfSameClass(): void
    {
        // 同一个类重复注册时不应误报冲突
        eval('namespace kuiper\\di\\tests; interface TestDupInterface7 { public function test(): void; }');
        eval('namespace kuiper\\di\\tests; class TestDupImpl7 implements TestDupInterface7 { public function test(): void {} }');

        $metadata = $this->createClassMetadata('kuiper\\di\\tests\\TestDupImpl7');
        $this->componentCollection->addComponent(new ComponentEntity(new Component(), $metadata));
        $this->componentCollection->addComponent(new ComponentEntity(new Component(), $metadata));

        $definitions = $this->source->getDefinitions();
        $this->assertInstanceOf(Reference::class, $definitions['kuiper\\di\\tests\\TestDupInterface7']);
    }

    public function testGetDefinitionsReturnsDefinitionForExistent(): void
    {
        eval('namespace kuiper\\di\\tests; class TestExistentComponent4 { public function __construct() {} }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestExistentComponent4');
        $component = new ComponentEntity(new Component(), $classMetadata);
        $this->componentCollection->addComponent($component);

        $definition = $this->source->getDefinition('kuiper\\di\\tests\\TestExistentComponent4');

        $this->assertNotNull($definition);
        $this->assertInstanceOf(AutowireDefinition::class, $definition);
    }

    public function testGetDefinitionsRegistersComponents(): void
    {
        eval('namespace kuiper\\di\\tests; class TestRegistersComponent4 { public function __construct() {} }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestRegistersComponent4');
        $component = new ComponentEntity(new Component(), $classMetadata);
        $this->componentCollection->addComponent($component);

        $definitions = $this->source->getDefinitions();

        $this->assertNotEmpty($definitions);
        $this->assertArrayHasKey('kuiper\\di\\tests\\TestRegistersComponent4', $definitions);
    }

    public function testGetDefinitionsUsesComponentName(): void
    {
        eval('namespace kuiper\\di\\tests; class TestComponentName4 { public function __construct() {} }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestComponentName4');
        $component = new ComponentEntity(new Component(), $classMetadata);
        $this->componentCollection->addComponent($component);

        $definitions = $this->source->getDefinitions();

        $this->assertArrayHasKey('kuiper\\di\\tests\\TestComponentName4', $definitions);
    }

    public function testGetDefinitionsThrowsForAbstractClass(): void
    {
        eval('namespace kuiper\\di\\tests; abstract class TestAbstractComponent5 { abstract public function test(): void; }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestAbstractComponent5');
        $component = new ComponentEntity(new Component(), $classMetadata);
        $this->componentCollection->addComponent($component);

        $this->expectException(InvalidAttribute::class);
        $this->expectExceptionMessage('it is an abstract class');

        $this->source->getDefinitions();
    }

    public function testGetDefinitionsThrowsForInterface(): void
    {
        eval('namespace kuiper\\di\\tests; interface TestInterfaceComponent5 { public function test(): void; }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestInterfaceComponent5');
        $component = new ComponentEntity(new Component(), $classMetadata);
        $this->componentCollection->addComponent($component);

        $this->expectException(InvalidAttribute::class);
        $this->expectExceptionMessage('it is an interface');

        $this->source->getDefinitions();
    }

    public function testGetDefinitionsThrowsForTrait(): void
    {
        eval('namespace kuiper\\di\\tests; trait TestTraitComponent5 { public function test(): void {} }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestTraitComponent5');
        $component = new ComponentEntity(new Component(), $classMetadata);
        $this->componentCollection->addComponent($component);

        $this->expectException(InvalidAttribute::class);
        $this->expectExceptionMessage('it is a trait');

        $this->source->getDefinitions();
    }

    public function testGetDefinitionsThrowsForNonPublicConstructor(): void
    {
        eval('namespace kuiper\\di\\tests; class TestPrivateConstructorComponent5 { private function __construct() {} }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestPrivateConstructorComponent5');
        $component = new ComponentEntity(new Component(), $classMetadata);
        $this->componentCollection->addComponent($component);

        $this->expectException(InvalidAttribute::class);
        $this->expectExceptionMessage('the constructor is not public');

        $this->source->getDefinitions();
    }

    public function testGetNonInstantiableReasonInterface(): void
    {
        eval('namespace kuiper\\di\\tests; interface TestReasonInterface5 { }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestReasonInterface5');
        $reason = $this->callPrivateMethod($this->source, 'getNonInstantiableReason', [$classMetadata]);
        $this->assertStringContainsString('interface', $reason);
    }

    public function testGetNonInstantiableReasonAbstract(): void
    {
        eval('namespace kuiper\\di\\tests; abstract class TestReasonAbstract5 { }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestReasonAbstract5');
        $reason = $this->callPrivateMethod($this->source, 'getNonInstantiableReason', [$classMetadata]);
        $this->assertStringContainsString('abstract class', $reason);
    }

    public function testGetNonInstantiableReasonTrait(): void
    {
        eval('namespace kuiper\\di\\tests; trait TestReasonTrait5 { }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestReasonTrait5');
        $reason = $this->callPrivateMethod($this->source, 'getNonInstantiableReason', [$classMetadata]);
        $this->assertStringContainsString('trait', $reason);
    }

    public function testGetNonInstantiableReasonNonPublicConstructor(): void
    {
        eval('namespace kuiper\\di\\tests; class TestReasonPrivateConstructor5 { private function __construct() {} }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestReasonPrivateConstructor5');
        $reason = $this->callPrivateMethod($this->source, 'getNonInstantiableReason', [$classMetadata]);
        $this->assertStringContainsString('constructor is not public', $reason);
    }

    public function testGetNonInstantiableReasonDefault(): void
    {
        eval('namespace kuiper\\di\\tests; class TestReasonDefault5 { private function __construct() {} }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestReasonDefault5');
        $reason = $this->callPrivateMethod($this->source, 'getNonInstantiableReason', [$classMetadata]);
        $this->assertStringContainsString('constructor is not public', $reason);
    }

    public function testGetDefinitionsCache(): void
    {
        eval('namespace kuiper\\di\\tests; class TestCacheComponent4 { public function __construct() {} }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestCacheComponent4');
        $component = new ComponentEntity(new Component(), $classMetadata);
        $this->componentCollection->addComponent($component);

        $definitions1 = $this->source->getDefinitions();
        $definitions2 = $this->source->getDefinitions();

        $this->assertSame($definitions1, $definitions2);
    }

    public function testGetDefinitionsIncludesServiceAttribute(): void
    {
        eval('namespace kuiper\\di\\tests; class TestServiceComponent5 { public function __construct() {} }');
        $classMetadata = $this->createClassMetadata('kuiper\\di\\tests\\TestServiceComponent5');
        $component = new ComponentEntity(new Service(), $classMetadata);
        $this->componentCollection->addComponent($component);

        $definitions = $this->source->getDefinitions();

        $this->assertArrayHasKey('kuiper\\di\\tests\\TestServiceComponent5', $definitions);
    }

    private function callPrivateMethod(object $object, string $method, array $args = []): mixed
    {
        $reflection = new \ReflectionClass($object);
        $method = $reflection->getMethod($method);
        $method->setAccessible(true);

        return $method->invokeArgs($object, $args);
    }

    /**
     * 创建 ClassMetadata 实例用于测试.
     *
     * @param string $className 类名
     *
     * @return ClassMetadata
     */
    /**
     * 静态登记（ComponentCollection::register）的组件必须能进主容器：
     * 扫描器此前用空的 ComponentCollection 初始化，静态登记的组件被丢弃.
     */
    public function testStaticallyRegisteredComponentReachesContainer(): void
    {
        ComponentCollection::clearInstance();
        eval('namespace kuiper\di\tests; class TestStaticComponent9 { public function __construct() {} }');
        $classMetadata = $this->createClassMetadata('kuiper\di\tests\TestStaticComponent9');
        ComponentCollection::register(new ComponentEntity(new Component(), $classMetadata));

        // 优先取进程已注册的 composer 自动加载器（monorepo 根 bootstrap 或
        // 拆包仓 vendor/bin/phpunit 都会加载），不手工拼接 vendor 路径，
        // monorepo 与拆包仓布局双兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, \kuiper\helper\Config::create([]));
        // 真实装配路径都会配置组件扫描：扫描器以全局集合为初始集合，
        // 静态登记的组件随之进入主容器
        $builder->componentScan(['kuiper\di\fixtures\scan']);
        $container = $builder->build();

        // 主容器绑定的组件集合必须包含静态登记的组件
        $collection = $container->get(ComponentCollection::class);
        $this->assertInstanceOf(ComponentCollection::class, $collection);
        $components = $collection->get(\kuiper\di\attribute\Component::class, \ReflectionAttribute::IS_INSTANCEOF);
        $this->assertGreaterThanOrEqual(1, count($components));
        $staticComponent = null;
        foreach ($components as $candidate) {
            if ('kuiper\di\tests\TestStaticComponent9' === $candidate->getComponentClass()->getName()) {
                $staticComponent = $candidate;
            }
        }
        $this->assertNotNull($staticComponent, '静态登记的组件必须进入主容器');
        $this->assertSame(
            'kuiper\di\tests\TestStaticComponent9',
            $staticComponent->getComponentClass()->getName()
        );
    }

    /**
     * 元数据属性的跳过必须限定在「元数据语义」场景：接口/抽象类（无法实例化）
     * 与 #[Configuration] 配置类。标注在具体类上的元数据属性（如实现类上的
     * #[RpcService]）此前被无条件跳过，该类失去容器定义——container->get 只能
     * 靠 autowiring 现场解析，#[Inject]/BeanAware 注入全部失效.
     */
    public function testMetadataAttributeOnConcreteClassStillCreatesDefinition(): void
    {
        eval('namespace kuiper\di\tests; class TestMetadataConcrete10 { public function __construct() {} }');
        eval('namespace kuiper\di\tests; interface TestMetadataInterface10 { public function test(): void; }');

        $collection = new ComponentCollection();
        $collection->addComponent(new ComponentEntity(
            new TestMetadataComponentAttribute(),
            $this->createClassMetadata('kuiper\di\tests\TestMetadataConcrete10')
        ));
        $collection->addComponent(new ComponentEntity(
            new TestMetadataComponentAttribute(),
            $this->createClassMetadata('kuiper\di\tests\TestMetadataInterface10')
        ));

        $definitions = (new ComponentDefinitionSource($collection))->getDefinitions();

        $this->assertArrayHasKey('kuiper\di\tests\TestMetadataConcrete10', $definitions);
        $this->assertArrayNotHasKey('kuiper\di\tests\TestMetadataInterface10', $definitions);
    }

    /**
     * 纯元数据属性（PureMetadataComponentInterface）标注在可实例化具体类上
     * 也不创建 bean 定义：标注类（如 #[Cacheable] DTO）只是标记用途，
     * 进容器会产生错误副作用（变成可注入 bean，多个标注类实现同一接口时
     * 还会触发歧义别名报错）.
     */
    public function testPureMetadataAttributeOnConcreteClassSkipsDefinition(): void
    {
        eval('namespace kuiper\di\tests; class TestPureMetadataConcrete11 { public function __construct() {} }');

        $collection = new ComponentCollection();
        $collection->addComponent(new ComponentEntity(
            new TestPureMetadataComponentAttribute(),
            $this->createClassMetadata('kuiper\di\tests\TestPureMetadataConcrete11')
        ));

        $definitions = (new ComponentDefinitionSource($collection))->getDefinitions();

        $this->assertArrayNotHasKey('kuiper\di\tests\TestPureMetadataConcrete11', $definitions);
    }

    private function createClassMetadata(string $className): ClassMetadata
    {
        $reflection = new \ReflectionClass($className);

        $fileName = $reflection->getFileName();
        if (false === $fileName) {
            $fileName = 'unknown';
        }

        $parentClass = $reflection->getParentClass();
        $parentClassName = false === $parentClass ? null : $parentClass->getName();

        return new ClassMetadata(
            $reflection->getName(),
            $reflection->getNamespaceName(),
            $fileName,
            $reflection->isInterface() ? 'interface' : ($reflection->isTrait() ? 'trait' : 'class'),
            $parentClassName,
            $reflection->getInterfaceNames(),
            $reflection->getTraitNames(),
            $reflection->isAbstract(),
            $reflection->isFinal(),
            method_exists($reflection, 'isReadOnly') ? $reflection->isReadOnly() : false
        );
    }
}

#[\Attribute(\Attribute::TARGET_CLASS)]
class TestMetadataComponentAttribute extends \kuiper\di\attribute\Component implements MetadataComponentInterface
{
}

#[\Attribute(\Attribute::TARGET_CLASS)]
class TestPureMetadataComponentAttribute extends \kuiper\di\attribute\Component implements PureMetadataComponentInterface
{
}
