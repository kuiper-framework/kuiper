<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\di;

use DI\Attribute\Inject;
use DI\Definition\FactoryDefinition;

use function DI\get;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\attribute\ConditionalOnMissingBean;
use kuiper\di\attribute\ConditionalOnMissingClass;
use kuiper\di\attribute\ConditionalOnProperty;
use kuiper\helper\ConfigInterface;

class ConfigurationDefinitionLoader
{
    public function __construct(
        private readonly ?ConfigInterface $config = null,
        private readonly ?ContainerBuilderInterface $builder = null,
    ) {
    }

    /**
     * @return array<mixed>
     */
    public function getDefinitions(object $configuration): array
    {
        // 配置类级的条件：依赖的可选包没装时，整个配置类不装配
        if (!$this->isConfigurationEnabled($configuration)) {
            return [];
        }

        // 先执行 getDefinitions()：配置类可能在这里合并默认配置，
        // #[ConditionalOnProperty] 依赖这些默认值
        $configuredDefinitions = [];
        if ($configuration instanceof DefinitionConfiguration) {
            $configuredDefinitions = $configuration->getDefinitions();
        }

        // 先收集当前配置类声明的所有 Bean 名称，
        // #[ConditionalOnMissingBean] 需要能识别同一配置类后续方法的 Bean
        $beans = [];
        $reflectionClass = new \ReflectionClass($configuration);
        foreach ($reflectionClass->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $reflectionAttributes = $method->getAttributes(Bean::class);
            if (empty($reflectionAttributes)) {
                continue;
            }
            /** @var Bean $bean */
            $bean = $reflectionAttributes[0]->newInstance();
            $name = $this->resolveBeanName($bean, $method);
            $beans[] = [$method, $bean, $name];
        }

        $definitions = [];
        // 只记录真正启用的 Bean：被其它条件禁用的 Bean 不应抑制 #[ConditionalOnMissingBean]
        $enabledBeanNames = [];
        foreach ($beans as [$method, $bean, $name]) {
            if (!$this->isEnabled($method, $name, $enabledBeanNames)) {
                continue;
            }
            $definitions[$name] = $this->createDefinition($bean, $configuration, $method);
            $enabledBeanNames[] = $name;
        }
        foreach ($configuredDefinitions as $name => $def) {
            $definitions[$name] = $def;
        }

        // 保证每个定义都带 name：PHP-DI 用 name 做循环依赖检测，
        // DI\value()/DI\factory() 创建的定义 name 为空，嵌套解析时会误报循环依赖
        foreach ($definitions as $name => $definition) {
            if ($definition instanceof \DI\Definition\Definition && '' === $definition->getName()) {
                $definition->setName((string) $name);
            }
        }

        return $definitions;
    }

    /**
     * 配置类级条件：#[ConditionalOnClass] / #[ConditionalOnMissingClass].
     *
     * 用于让依赖可选包的组件整体不装配（包没装时跳过，而不是类不存在的错误）。
     */
    private function isConfigurationEnabled(object $configuration): bool
    {
        $reflectionClass = new \ReflectionClass($configuration);
        foreach ($reflectionClass->getAttributes(ConditionalOnClass::class) as $attribute) {
            if (!$attribute->newInstance()->matches()) {
                return false;
            }
        }
        foreach ($reflectionClass->getAttributes(ConditionalOnMissingClass::class) as $attribute) {
            $className = $attribute->newInstance()->className;
            if (class_exists($className) || interface_exists($className)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 处理 #[ConditionalOnClass] / #[ConditionalOnMissingClass] / #[ConditionalOnProperty].
     */
    /**
     * @param string[] $configBeanNames 当前配置类声明的所有 Bean 名称
     */
    private function isEnabled(\ReflectionMethod $method, string $ownBeanName = '', array $configBeanNames = []): bool
    {
        foreach ($method->getAttributes(ConditionalOnClass::class) as $attribute) {
            if (!$attribute->newInstance()->matches()) {
                return false;
            }
        }
        foreach ($method->getAttributes(ConditionalOnMissingClass::class) as $attribute) {
            $className = $attribute->newInstance()->className;
            if (class_exists($className) || interface_exists($className)) {
                return false;
            }
        }
        foreach ($method->getAttributes(ConditionalOnMissingBean::class) as $attribute) {
            $beanName = $attribute->newInstance()->beanName;
            if (null !== $this->builder && $this->builder->hasDefinition($beanName)) {
                return false;
            }
            // 同一配置类中其他方法提供了同名 Bean（排除自身）
            if ($beanName !== $ownBeanName && in_array($beanName, $configBeanNames, true)) {
                return false;
            }
        }
        foreach ($method->getAttributes(ConditionalOnProperty::class) as $attribute) {
            $condition = $attribute->newInstance();
            $value = $this->config?->get($condition->name);
            if (null === $value) {
                return false;
            }
            if (null !== $condition->hasValue && $value !== $condition->hasValue) {
                return false;
            }
        }

        return true;
    }

    private function resolveBeanName(Bean $beanAnnotation, \ReflectionMethod $method): string
    {
        $name = $beanAnnotation->getName();
        if (null === $name) {
            $returnType = $method->getReturnType();
            $name = $returnType instanceof \ReflectionNamedType && !$returnType->isBuiltin()
                ? $returnType->getName()
                : $method->getName();
        }

        return $name;
    }

    private function createDefinition(Bean $beanAnnotation, object $configuration, \ReflectionMethod $method): FactoryDefinition
    {
        $name = $beanAnnotation->getName();
        if (null === $name) {
            $returnType = $method->getReturnType();
            if ($returnType instanceof \ReflectionNamedType && !$returnType->isBuiltin()) {
                $name = $returnType->getName();
            } else {
                $name = $method->getName();
            }
        }

        return new FactoryDefinition($name, [$configuration, $method->getName()], $this->resolveMethodParameters($method));
    }

    /**
     * Resolve method parameters by processing method-level and parameter-level Inject attributes.
     *
     * @param \ReflectionMethod $method The method to resolve parameters for
     *
     * @return array<string, mixed> Resolved parameters with DI references
     */
    private function resolveMethodParameters(\ReflectionMethod $method): array
    {
        $parameters = [];

        // Process method-level Inject attribute
        $this->resolveMethodLevelInject($method, $parameters);

        // Process parameter-level Inject attributes
        $this->resolveParameterLevelInject($method, $parameters);

        return $parameters;
    }

    /**
     * Resolve method-level Inject attribute.
     *
     * @param \ReflectionMethod    $method
     * @param array<string, mixed> &$parameters Parameters array to populate
     *
     * @param-out array<string, mixed> $parameters
     *
     * @return void
     */
    private function resolveMethodLevelInject(\ReflectionMethod $method, array &$parameters): void
    {
        $attributes = $method->getAttributes(Inject::class);
        if (empty($attributes)) {
            return;
        }

        /** @var Inject $inject */
        $inject = $attributes[0]->newInstance();
        // @phpstan-ignore paramOut.type
        foreach ($inject->getParameters() as $key => $parameterName) {
            // @phpstan-ignore paramOut.type
            $parameters[$key] = get($parameterName);
        }
    }

    /**
     * Resolve parameter-level Inject attributes.
     *
     * @param \ReflectionMethod    $method     The method to process
     * @param array<string, mixed> $parameters Parameters array to populate (passed by reference)
     *
     * @param-out array<string, mixed> $parameters
     *
     * @return void
     */
    private function resolveParameterLevelInject(\ReflectionMethod $method, array &$parameters): void
    {
        foreach ($method->getParameters() as $parameter) {
            $attributes = $parameter->getAttributes(Inject::class);
            if (empty($attributes)) {
                continue;
            }

            /** @var Inject $inject */
            $inject = $attributes[0]->newInstance();
            $injectName = $inject->getName();
            if (is_string($injectName)) {
                $parameters[$parameter->getName()] = get($injectName);
            }
        }
    }
}
