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

namespace kuiper\db\metadata;

class NamingContext
{
    /**
     * @var \ReflectionClass<object>|null
     */
    private ?\ReflectionClass $entityClass = null;

    private ?string $annotationValue = null;

    private ?string $propertyName = null;

    /**
     * @return \ReflectionClass<object>
     */
    public function getEntityClass(): \ReflectionClass
    {
        if (null === $this->entityClass) {
            throw new \LogicException('entity class is not set');
        }

        return $this->entityClass;
    }

    /**
     * @param \ReflectionClass<object> $entityClass
     */
    public function setEntityClass(\ReflectionClass $entityClass): void
    {
        $this->entityClass = $entityClass;
    }

    public function getEntityClassShortName(): string
    {
        if (null === $this->entityClass) {
            throw new \LogicException('entity class is not set');
        }

        return $this->entityClass->getShortName();
    }

    /**
     * @return string|null
     */
    public function getAnnotationValue(): ?string
    {
        return $this->annotationValue;
    }

    public function setAnnotationValue(string $annotationValue): void
    {
        $this->annotationValue = $annotationValue;
    }

    /**
     * @return string|null
     */
    public function getPropertyName(): ?string
    {
        return $this->propertyName;
    }

    public function setPropertyName(string $propertyName): void
    {
        $this->propertyName = $propertyName;
    }
}
