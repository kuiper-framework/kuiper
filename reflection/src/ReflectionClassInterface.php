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
 * Interface for class metadata.
 * Method names are consistent with \ReflectionClass for familiarity.
 */
interface ReflectionClassInterface
{
    /**
     * Gets the class name.
     * Consistent with \ReflectionClass::getName().
     *
     * @return string the fully qualified class name
     */
    public function getName(): string;

    /**
     * Gets the namespace name.
     * Consistent with \ReflectionClass::getNamespaceName().
     *
     * @return string the namespace name
     */
    public function getNamespaceName(): string;

    /**
     * Gets the filename of the file where the class is defined.
     * Consistent with \ReflectionClass::getFileName().
     *
     * @return string the filename
     */
    public function getFileName(): string;

    /**
     * Checks if the class is an interface.
     * Consistent with \ReflectionClass::isInterface().
     *
     * @return bool true if the class is an interface, false otherwise
     */
    public function isInterface(): bool;

    /**
     * Checks if the class is a trait.
     * Consistent with \ReflectionClass::isTrait().
     *
     * @return bool true if the class is a trait, false otherwise
     */
    public function isTrait(): bool;

    /**
     * Checks if the class is abstract.
     * Consistent with \ReflectionClass::isAbstract().
     *
     * @return bool true if the class is abstract, false otherwise
     */
    public function isAbstract(): bool;

    /**
     * Checks if the class is final.
     * Consistent with \ReflectionClass::isFinal().
     *
     * @return bool true if the class is final, false otherwise
     */
    public function isFinal(): bool;

    /**
     * Checks if the class is readonly.
     * Consistent with \ReflectionClass::isReadOnly() (PHP 8.2+).
     *
     * @return bool true if the class is readonly, false otherwise
     */
    public function isReadOnly(): bool;

    /**
     * Checks if the class is instantiable.
     * Consistent with \ReflectionClass::isInstantiable().
     *
     * @return bool true if the class is instantiable, false otherwise
     */
    public function isInstantiable(): bool;

    /**
     * Gets the parent class name.
     * Consistent with \ReflectionClass::getParentClass(), but returns string instead of ReflectionClass.
     *
     * @return string|null the parent class name, or null if there is no parent
     */
    public function getParentClass(): ?string;

    /**
     * Gets the interface names.
     * Consistent with \ReflectionClass::getInterfaceNames().
     *
     * @return string[] the interface names
     */
    public function getInterfaceNames(): array;

    /**
     * Gets the trait names.
     * Consistent with \ReflectionClass::getTraitNames().
     *
     * @return string[] the trait names
     */
    public function getTraitNames(): array;

    /**
     * Converts to \ReflectionClass.
     * This is the ONLY point where the class is actually loaded.
     *
     * @return \ReflectionClass<object> the reflection class object
     */
    /**
     * @return \ReflectionClass<object>
     */
    public function toReflectionClass(): \ReflectionClass;

    /**
     * Serializes to array for caching.
     *
     * @return array<string, mixed> the serialized data
     */
    public function toArray(): array;

    /**
     * Creates from cached array.
     *
     * @param array<string, mixed> $data the cached data
     *
     * @return self the instance
     */
    public static function fromArray(array $data): self;

    /**
     * Gets all attribute metadata.
     * Compatible with ReflectionClass::getAttributes() signature.
     *
     * @param string|null $name  Filter by attribute name (fully qualified class name)
     * @param int         $flags Flags for determining how to filter the results
     *                           - 0: only return attributes that are of the class name
     *                           - ReflectionAttribute::IS_INSTANCEOF: use instanceof for filtering
     *
     * @return ReflectionAttributeInterface[] list of matching attribute metadata
     */
    public function getAttributes(?string $name = null, int $flags = 0): array;

    /**
     * Checks if class has a specific attribute.
     *
     * @param string $attributeName Fully qualified attribute class name
     *
     * @return bool true if the class has the attribute, false otherwise
     */
    public function hasAttribute(string $attributeName): bool;
}
