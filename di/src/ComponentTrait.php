<?php

declare(strict_types=1);

namespace kuiper\di;

trait ComponentTrait
{
    /**
     * @var \ReflectionClass<object>
     */
    private \ReflectionClass $componentClass;

    /**
     * @return \ReflectionClass<object>
     */
    public function getComponentClass(): \ReflectionClass
    {
        return $this->componentClass;
    }

    /**
     * @param \ReflectionClass<object> $componentClass
     */
    public function setComponentClass(\ReflectionClass $componentClass): void
    {
        $this->componentClass = $componentClass;
    }
}
