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

use DI\Definition\ObjectDefinition;
use DI\Definition\ObjectDefinition\MethodInjection;
use DI\Definition\Reference;

class BeanAwareInjection
{
    private const MAX_METHODS = 1;
    private const MAX_PARAMETERS = 1;

    /**
     * @var callable
     */
    private $methodInjectionFactory;

    public function __construct(
        private readonly string $awareInterfaceName,
        private readonly string $setter,
        callable $methodInjectionFactory,
    ) {
        $this->validateMethodInjectionFactory($methodInjectionFactory);
        $this->methodInjectionFactory = $methodInjectionFactory;
    }

    /**
     * @throws \InvalidArgumentException if the factory is not callable
     */
    private function validateMethodInjectionFactory(callable $factory): void
    {
        // Additional safety check for array callables [class, method]
        if (is_array($factory)) {
            [$class, $method] = $factory;
            // PHP 的 callable 数组形式保证方法名为字符串，这里只需校验第一段必须是类名字符串
            if (!is_string($class)) {
                throw new \InvalidArgumentException('Array callable must be in format [className, methodName]');
            }
            if (!class_exists($class) || !method_exists($class, $method)) {
                throw new \InvalidArgumentException(sprintf('Invalid method injection factory: %s::%s', $class, $method));
            }
        }
    }

    public function getInterfaceName(): string
    {
        return $this->awareInterfaceName;
    }

    public function match(string $className): bool
    {
        return is_a($className, $this->awareInterfaceName, true);
    }

    public function inject(ObjectDefinition $definition): void
    {
        foreach ($definition->getMethodInjections() as $injection) {
            if ($injection->getMethodName() === $this->setter) {
                return;
            }
        }

        // Call the validated factory directly (safer than call_user_func)
        $parameters = ($this->methodInjectionFactory)($definition);
        $definition->addMethodInjection(new MethodInjection($this->setter, $parameters));
    }

    /**
     * @param class-string $awareInterfaceName
     *
     * @throws \InvalidArgumentException if the interface is not valid for bean-aware injection
     * @throws \ReflectionException      if the interface does not exist
     */
    public static function create(string $awareInterfaceName): BeanAwareInjection
    {
        if (!interface_exists($awareInterfaceName)) {
            throw new \InvalidArgumentException(sprintf('Interface %s does not exist', $awareInterfaceName));
        }
        $reflectionClass = new \ReflectionClass($awareInterfaceName);

        // Only check public methods for security
        $methods = $reflectionClass->getMethods(\ReflectionMethod::IS_PUBLIC);
        if (count($methods) > self::MAX_METHODS) {
            throw new \InvalidArgumentException(sprintf('%s should have only %d method(s), found %d', $awareInterfaceName, self::MAX_METHODS, count($methods)));
        }

        if (empty($methods)) {
            throw new \InvalidArgumentException(sprintf('%s must have at least one public method', $awareInterfaceName));
        }

        $method = $methods[0];
        $parameters = $method->getParameters();

        if (count($parameters) > self::MAX_PARAMETERS) {
            throw new \InvalidArgumentException(sprintf('%s::%s should have only %d parameter(s), found %d', $awareInterfaceName, $method->getName(), self::MAX_PARAMETERS, count($parameters)));
        }

        if (empty($parameters)) {
            throw new \InvalidArgumentException(sprintf('%s::%s must have at least one parameter', $awareInterfaceName, $method->getName()));
        }

        $parameter = $parameters[0];
        $parameterType = $parameter->getType();

        // Handle union types (not supported)
        if ($parameterType instanceof \ReflectionUnionType) {
            throw new \InvalidArgumentException(sprintf('%s::%s parameter %s has union type %s. Union types are not supported for bean-aware interfaces. Use a single class type instead.', $awareInterfaceName, $method->getName(), $parameter->getName(), self::formatUnionType($parameterType)));
        }

        // Handle intersection types (not supported)
        if ($parameterType instanceof \ReflectionIntersectionType) {
            throw new \InvalidArgumentException(sprintf('%s::%s parameter %s has intersection type %s. Intersection types are not supported for bean-aware interfaces.', $awareInterfaceName, $method->getName(), $parameter->getName(), self::formatIntersectionType($parameterType)));
        }

        // Handle no type (mixed)
        if (null === $parameterType) {
            throw new \InvalidArgumentException(sprintf('%s::%s parameter %s must have a type hint', $awareInterfaceName, $method->getName(), $parameter->getName()));
        }

        if (!$parameterType instanceof \ReflectionNamedType || $parameterType->isBuiltin()) {
            throw new \InvalidArgumentException(sprintf('%s::%s parameter %s must be a class type. Built-in types are not supported.', $awareInterfaceName, $method->getName(), $parameter->getName()));
        }

        $setter = $method->getName();
        $beanName = $parameterType->getName();

        return new self($awareInterfaceName, $setter, static function () use ($beanName): array {
            return [new Reference($beanName)];
        });
    }

    /**
     * Formats a union type for error messages.
     *
     * @param \ReflectionUnionType $type The union type to format
     *
     * @return string Formatted type string (e.g., "string|int")
     */
    private static function formatUnionType(\ReflectionUnionType $type): string
    {
        $types = array_map(
            fn (\ReflectionType $t): string => $t instanceof \ReflectionNamedType ? $t->getName() : $t::class,
            $type->getTypes()
        );

        return implode('|', $types);
    }

    /**
     * Formats an intersection type for error messages.
     *
     * @param \ReflectionIntersectionType $type The intersection type to format
     *
     * @return string Formatted type string (e.g., "Countable&Iterator")
     */
    private static function formatIntersectionType(\ReflectionIntersectionType $type): string
    {
        $types = array_map(
            fn (\ReflectionType $t): string => $t instanceof \ReflectionNamedType ? $t->getName() : $t::class,
            $type->getTypes()
        );

        return implode('&', $types);
    }
}
