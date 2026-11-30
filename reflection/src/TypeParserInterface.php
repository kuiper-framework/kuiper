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

interface TypeParserInterface
{
    /**
     * Parses a type string into a ReflectionTypeInterface instance.
     *
     * Supports parsing various type formats including:
     * - Primitive types: "string", "int", "bool", "float"
     * - Nullable types: "?string", "?int"
     * - Array types: "string[]", "int[][]"
     * - Generic arrays: "array<string>", "array<int, string>"
     * - Union types: "string|int", "null|bool|string"
     * - Class names: "stdClass", "My\Namespace\MyClass"
     * - Special types: "mixed", "void", "object", "resource", "null"
     *
     * @param string $typeString The type string to parse
     *
     * @return ReflectionTypeInterface The parsed type representation
     *
     * @throws \InvalidArgumentException If the type string is empty or invalid
     */
    public function parse(string $typeString): ReflectionTypeInterface;
}
