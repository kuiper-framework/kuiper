<?php

declare(strict_types=1);

namespace kuiper\di;

use DI\Definition\Definition;
use DI\Definition\Exception\InvalidAttribute;
use DI\Definition\Reference;
use DI\Definition\Source\DefinitionSource;
use kuiper\di\attribute\Component as ComponentAttribute;
use kuiper\di\attribute\Configuration;
use kuiper\reflection\ReflectionClassInterface;

class ComponentDefinitionSource implements DefinitionSource
{
    /**
     * null 表示尚未构建；空数组表示确实没有组件（避免每次调用重扫）.
     *
     * @var array<string, Definition>|null
     */
    private ?array $definitions = null;

    public function __construct(
        private readonly ComponentCollection $componentCollection,
    ) {
    }

    public function getDefinition(string $name): ?Definition
    {
        return $this->getDefinitions()[$name] ?? null;
    }

    public function getDefinitions(): array
    {
        if (null === $this->definitions) {
            $this->definitions = [];
            foreach ($this->componentCollection->get(ComponentAttribute::class, \ReflectionAttribute::IS_INSTANCEOF) as $component) {
                $componentClass = $component->getComponentClass();
                $className = $componentClass->getName();
                $attribute = $component->getComponentAttribute();

                // 元数据组件由对应模块处理，不创建对象定义。跳过必须限定在
                // 「元数据语义」场景：
                // - 纯元数据属性（PureMetadataComponentInterface，如 #[Cacheable]
                //   DTO）即使标注类可实例化也不创建 bean 定义：标注类进容器会产生
                //   错误副作用（变成可注入 bean，多个标注类实现同一接口时还会触发
                //   歧义别名报错）；
                // - 接口/抽象类无法实例化（#[RpcClient]/#[RpcService] 标注在
                //   接口上，由 RpcClientConfiguration 生成代理）；
                // - #[Configuration] 配置类由 ConfigurationDefinitionLoader
                //   生成 Bean 定义，不应再作为普通组件登记（否则配置类会多出
                //   一份独立实例，且多个配置类实现同一标记接口时接口别名互相覆盖）。
                // 其余标注在具体类上的元数据属性（如实现类上的 #[RpcService]）
                // 不跳过：无条件 continue 会让该类失去容器定义，container->get
                // 只能靠 autowiring 现场解析（#[Inject]/BeanAware 注入全部失效）
                if ($attribute instanceof MetadataComponentInterface
                    && ($attribute instanceof PureMetadataComponentInterface
                        || !$componentClass->isInstantiable()
                        || $attribute instanceof Configuration)) {
                    continue;
                }

                if (!$componentClass->isInstantiable()) {
                    $reason = $this->getNonInstantiableReason($componentClass);
                    throw new InvalidAttribute(sprintf('Cannot use %s attribute on %s: %s Only concrete classes (non-abstract, non-interface) can be used as components. Ensure the class has a proper constructor and is not marked as abstract or interface.', get_class($component), $className, $reason));
                }

                // 始终创建类本身的定义，允许 autowiring 补充构造器/属性注入
                $this->definitions[$className] = new ComponentDefinition($className);

                // 如果指定了 value，添加别名
                if (!empty($attribute->value)) {
                    $this->definitions[$attribute->value] = $this->reference($attribute->value, $className);
                } else {
                    // 没有 value 时，使用接口名作为别名
                    foreach ($componentClass->getInterfaceNames() as $interfaceName) {
                        $existing = $this->definitions[$interfaceName] ?? null;
                        if ($existing instanceof Reference && $existing->getTargetEntryName() !== $className) {
                            // 两个组件实现同一接口时，此前后者静默覆盖前者，
                            // 解析结果取决于扫描顺序；显式报错让使用者决定别名
                            throw new InvalidAttribute(sprintf('Ambiguous components for interface %s: both %s and %s declare it. Use #[Component(value: ...)] on one of them to disambiguate.', $interfaceName, $existing->getTargetEntryName(), $className));
                        }
                        $this->definitions[$interfaceName] = $this->reference($interfaceName, $className);
                    }
                }
            }
        }

        return $this->definitions;
    }

    /**
     * 创建带名称的别名定义。
     *
     * PHP-DI 用定义名做循环依赖检测，匿名 Reference 会在嵌套解析时误报循环依赖。
     */
    private function reference(string $name, string $target): Reference
    {
        $reference = new Reference($target);
        $reference->setName($name);

        return $reference;
    }

    /**
     * Get a human-readable reason why a class is not instantiable from ClassMetadata.
     *
     * @param ReflectionClassInterface $class The class metadata to check
     *
     * @return string A descriptive message
     */
    private function getNonInstantiableReason(ReflectionClassInterface $class): string
    {
        if ($class->isInterface()) {
            return 'it is an interface. ';
        }

        if ($class->isAbstract()) {
            return 'it is an abstract class. ';
        }

        if ($class->isTrait()) {
            return 'it is a trait. ';
        }

        $reflection = $class->toReflectionClass();
        $constructor = $reflection->getConstructor();
        if ($constructor && !$constructor->isPublic()) {
            return 'the constructor is not public. ';
        }

        return 'it cannot be instantiated. ';
    }
}
