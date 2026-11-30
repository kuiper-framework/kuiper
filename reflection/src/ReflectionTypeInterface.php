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

interface ReflectionTypeInterface extends TypeFilterInterface
{
    /**
     * Gets type string.
     *
     * @return string
     */
    public function getName(): string;

    /**
     * Checks if null is allowed.
     *
     * @return bool
     */
    public function allowsNull(): bool;

    /**
     * Returns a new instance with the specified nullability setting.
     *
     * @param bool $allowsNull Whether null values should be allowed
     *
     * @return ReflectionTypeInterface A new instance with updated nullability
     */
    public function withAllowsNull(bool $allowsNull): ReflectionTypeInterface;

    /**
     * @return string
     */
    public function __toString(): string;

    /**
     * Checks if the type is a primitive type.
     *
     * Primitive types include: int, float, string, bool, null, resource,
     * mixed, void, object, and unknown array types.
     *
     * @return bool True if the type is primitive, false otherwise
     */
    public function isPrimitive(): bool;

    /**
     * Checks if the type is an array type.
     *
     * Returns true for typed arrays (e.g., string[], int[][], array<string>).
     *
     * @return bool True if the type is an array, false otherwise
     */
    public function isArray(): bool;

    /**
     * Checks if the type is a scalar type.
     *
     * Scalar types include: int, float, string, and bool.
     *
     * @return bool True if the type is scalar, false otherwise
     */
    public function isScalar(): bool;

    /**
     * Checks if the type is a compound type.
     *
     * Compound types include arrays (when typed) and objects.
     * Returns true for array types with unknown element type.
     *
     * @return bool True if the type is compound, false otherwise
     */
    public function isCompound(): bool;

    /**
     * Checks if the type is a pseudo type.
     *
     * Pseudo types are special PHPDoc types that are not native PHP types,
     * such as mixed and void.
     *
     * @return bool True if the type is a pseudo type, false otherwise
     */
    public function isPseudo(): bool;

    /**
     * Checks if the type is the null type.
     *
     * @return bool True if the type is null, false otherwise
     */
    public function isNull(): bool;

    /**
     * Checks if the type is a resource type.
     *
     * @return bool True if the type is resource, false otherwise
     */
    public function isResource(): bool;

    /**
     * Checks if the type is a class type.
     *
     * Returns true for specific class/interface/trait names.
     * Use isObject() to check for generic object type.
     *
     * @return bool True if the type is a class, false otherwise
     */
    public function isClass(): bool;

    /**
     * Checks if the type is an object type.
     *
     * Returns true for both generic object type and specific class types.
     *
     * @return bool True if the type is an object, false otherwise
     */
    public function isObject(): bool;

    /**
     * Checks if the type is a composite (union) type.
     *
     * Composite types represent multiple possible types using the union operator (|),
     * such as "string|int" or "null|bool|string".
     *
     * @return bool True if the type is composite, false otherwise
     */
    public function isComposite(): bool;

    /**
     * Checks if the type is an unknown type.
     *
     * Unknown types include mixed type and arrays without specified element type.
     *
     * @return bool True if the type is unknown, false otherwise
     */
    public function isUnknown(): bool;

    /**
     * Checks if the type is equal to another type.
     *
     * @param ReflectionTypeInterface $other The type to compare with
     *
     * @return bool True if types are equal
     */
    public function equals(ReflectionTypeInterface $other): bool;
}
