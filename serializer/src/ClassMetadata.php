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

namespace kuiper\serializer;

class ClassMetadata
{
    /**
     * @var Field[]
     */
    private array $getters = [];

    /**
     * @var Field[]
     */
    private array $setters = [];

    /**
     * @var array<string, Field>
     */
    private array $constructorArgs = [];

    /**
     * ClassMetadata constructor.
     */
    public function __construct(private readonly string $className)
    {
    }

    /**
     * @return bool
     */
    public function hasConstructor(): bool
    {
        return !empty($this->constructorArgs);
    }

    public function getClassName(): string
    {
        return $this->className;
    }

    public function addSetter(Field $field): void
    {
        $this->setters[$field->getName()] = $field;
    }

    public function addGetter(Field $field): void
    {
        $this->getters[$field->getName()] = $field;
    }

    public function addConstructorArg(Field $field): void
    {
        $this->constructorArgs[$field->getName()] = $field;
    }

    public function getSetter(string $name): ?Field
    {
        return $this->setters[$name] ?? null;
    }

    public function getGetter(string $name): ?Field
    {
        return $this->getters[$name] ?? null;
    }

    /**
     * @return Field[]
     */
    public function getGetters(): array
    {
        return array_values($this->getters);
    }

    /**
     * @return Field[]
     */
    public function getSetters(): array
    {
        return array_values($this->setters);
    }

    /**
     * @return array<mixed>
     * @return array<mixed>
     */
    /**
     * @return array<string, Field>
     */
    public function getConstructorArgs(): array
    {
        return $this->constructorArgs;
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'className' => $this->className,
            'getters' => array_values($this->getters),
            'setters' => array_values($this->setters),
            'constructorArgs' => array_values($this->constructorArgs),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $className = $data['className'] ?? '';
        $this->className = is_scalar($className) ? (string) $className : '';
        foreach ((array) ($data['getters'] ?? []) as $field) {
            if ($field instanceof Field) {
                $this->getters[$field->getName()] = $field;
            }
        }
        foreach ((array) ($data['setters'] ?? []) as $field) {
            if ($field instanceof Field) {
                $this->setters[$field->getName()] = $field;
            }
        }
        foreach ((array) ($data['constructorArgs'] ?? []) as $field) {
            if ($field instanceof Field) {
                $this->constructorArgs[$field->getName()] = $field;
            }
        }
    }
}
