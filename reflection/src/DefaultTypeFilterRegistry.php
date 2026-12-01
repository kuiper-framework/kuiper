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

namespace kuiper\reflection;

use kuiper\reflection\filter\ArrayTypeFilter;
use kuiper\reflection\filter\BooleanTypeFilter;
use kuiper\reflection\filter\CallableTypeFilter;
use kuiper\reflection\filter\ClassTypeFilter;
use kuiper\reflection\filter\CompositeTypeFilter;
use kuiper\reflection\filter\FloatTypeFilter;
use kuiper\reflection\filter\IntegerTypeFilter;
use kuiper\reflection\filter\IterableTypeFilter;
use kuiper\reflection\filter\MapTypeFilter;
use kuiper\reflection\filter\NullTypeFilter;
use kuiper\reflection\filter\ObjectTypeFilter;
use kuiper\reflection\filter\ResourceTypeFilter;
use kuiper\reflection\filter\StringTypeFilter;
use kuiper\reflection\type\ArrayType;
use kuiper\reflection\type\BooleanType;
use kuiper\reflection\type\CallableType;
use kuiper\reflection\type\ClassType;
use kuiper\reflection\type\CompositeType;
use kuiper\reflection\type\FloatType;
use kuiper\reflection\type\IntegerType;
use kuiper\reflection\type\IterableType;
use kuiper\reflection\type\MapType;
use kuiper\reflection\type\NullType;
use kuiper\reflection\type\ObjectType;
use kuiper\reflection\type\ResourceType;
use kuiper\reflection\type\StringType;
use kuiper\reflection\type\VoidType;

/**
 * Default implementation of type filter registry.
 *
 * Contains built-in mappings for all framework-supported types and filters
 */
class DefaultTypeFilterRegistry implements TypeFilterRegistryInterface
{
    /**
     * @var array<string, string> Mapping from type class names to filter class names
     */
    private array $filters = [];

    /**
     * @var array<string, TypeFilterInterface> Cached filter instances for stateless filters
     */
    private array $filterInstances = [];

    public function __construct()
    {
        $this->registerDefaultFilters();
    }

    /**
     * Registers framework built-in type and filter mappings.
     */
    private function registerDefaultFilters(): void
    {
        $this->filters = [
            ArrayType::class => ArrayTypeFilter::class,
            BooleanType::class => BooleanTypeFilter::class,
            CallableType::class => CallableTypeFilter::class,
            ClassType::class => ClassTypeFilter::class,
            CompositeType::class => CompositeTypeFilter::class,
            FloatType::class => FloatTypeFilter::class,
            IntegerType::class => IntegerTypeFilter::class,
            IterableType::class => IterableTypeFilter::class,
            MapType::class => MapTypeFilter::class,
            NullType::class => NullTypeFilter::class,
            ObjectType::class => ObjectTypeFilter::class,
            ResourceType::class => ResourceTypeFilter::class,
            StringType::class => StringTypeFilter::class,
            VoidType::class => NullTypeFilter::class,
        ];
    }

    public function register(string $typeClass, string $filterClass): void
    {
        // Validate type class exists and implements correct interface
        if (!class_exists($typeClass)) {
            throw new \InvalidArgumentException(sprintf('Type class "%s" does not exist', $typeClass));
        }

        if (!is_subclass_of($typeClass, ReflectionTypeInterface::class)) {
            throw new \InvalidArgumentException(sprintf('Type class "%s" must implement %s', $typeClass, ReflectionTypeInterface::class));
        }

        // Validate filter class exists and implements correct interface
        if (!class_exists($filterClass)) {
            throw new \InvalidArgumentException(sprintf('Filter class "%s" does not exist', $filterClass));
        }

        if (!is_subclass_of($filterClass, TypeFilterInterface::class)) {
            throw new \InvalidArgumentException(sprintf('Filter class "%s" must implement %s', $filterClass, TypeFilterInterface::class));
        }

        $this->filters[$typeClass] = $filterClass;
    }

    public function has(string $typeClass): bool
    {
        return isset($this->filters[$typeClass]);
    }

    public function getFilter(ReflectionTypeInterface $type): ?TypeFilterInterface
    {
        $typeClass = get_class($type);

        if (!isset($this->filters[$typeClass])) {
            return null;
        }

        /** @var class-string<TypeFilterInterface> $filterClass */
        $filterClass = $this->filters[$typeClass];

        // Create singleton instance for stateless filters
        if ($this->isStatelessFilter($filterClass)) {
            return $this->filterInstances[$filterClass]
                ?? ($this->filterInstances[$filterClass] = new $filterClass($type));
        }

        return new $filterClass($type);
    }

    public function getRegisteredTypes(): array
    {
        return array_keys($this->filters);
    }

    /**
     * Determines if a filter class is stateless (can be cached as singleton).
     *
     * 无状态过滤器通过实现 StatelessTypeFilterInterface 声明，避免新增
     * 过滤器时忘记同步硬编码列表。
     *
     * @param string $filterClass The filter class name
     *
     * @return bool True if the filter is stateless
     */
    private function isStatelessFilter(string $filterClass): bool
    {
        return is_subclass_of($filterClass, StatelessTypeFilterInterface::class);
    }
}
