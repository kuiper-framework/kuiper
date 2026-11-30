<?php

declare(strict_types=1);

namespace kuiper\di;

use kuiper\reflection\ReflectionClassInterface;

class Component
{
    public function __construct(
        private readonly object $componentAttribute,
        private readonly ReflectionClassInterface $componentClass,
    ) {
    }

    public function getComponentAttribute(): object
    {
        return $this->componentAttribute;
    }

    public function getComponentClass(): ReflectionClassInterface
    {
        return $this->componentClass;
    }
}
