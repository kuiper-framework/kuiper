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

/**
 * Type filter registry interface.
 *
 * Manages the mapping between type classes and filter classes, supports dynamic registration of custom types and filters
 */
interface TypeFilterRegistryInterface
{
    /**
     * Registers the mapping relationship between type and filter.
     *
     * @param string $typeClass   Type class name (must implement ReflectionTypeInterface)
     * @param string $filterClass Filter class name (must implement TypeFilterInterface)
     *
     * @throws \InvalidArgumentException If class does not exist or interface does not match
     */
    public function register(string $typeClass, string $filterClass): void;

    /**
     * Checks if a filter is registered for the specified type.
     *
     * @param string $typeClass Type class name
     *
     * @return bool
     */
    public function has(string $typeClass): bool;

    /**
     * Gets the filter instance for the specified type.
     *
     * @param ReflectionTypeInterface $type Type object
     *
     * @return TypeFilterInterface|null Returns filter instance, null if not registered
     */
    public function getFilter(ReflectionTypeInterface $type): ?TypeFilterInterface;

    /**
     * Gets all registered type class names.
     *
     * @return string[]
     */
    public function getRegisteredTypes(): array;
}
