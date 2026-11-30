<?php

declare(strict_types=1);

namespace kuiper\di\attribute;

#[\Attribute(\Attribute::TARGET_CLASS)]
class Component
{
    public function __construct(public readonly ?string $value = null)
    {
    }
}
