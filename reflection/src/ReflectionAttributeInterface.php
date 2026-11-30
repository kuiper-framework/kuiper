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
 * Interface for attribute metadata.
 * Provides static analysis information about PHP 8 attributes.
 */
interface ReflectionAttributeInterface
{
    /**
     * Gets the attribute name.
     * Returns the fully qualified class name of the attribute.
     *
     * @return string the attribute name
     */
    public function getName(): string;

    /**
     * Gets the attribute arguments.
     * Returns the arguments passed to the attribute constructor.
     *
     * @return array<array{type: string, value: mixed, name: string|null}> list of arguments
     */
    public function getArguments(): array;

    /**
     * Creates the attribute instance.
     * Instantiates the attribute class with the stored arguments.
     *
     * @return object the attribute instance
     *
     * @throws \ReflectionException if the attribute class does not exist or cannot be instantiated
     */
    public function newInstance(): object;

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
}
