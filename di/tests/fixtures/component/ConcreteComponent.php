<?php

declare(strict_types=1);

namespace kuiper\di\tests\fixtures\component;

use kuiper\di\attribute\Component;

#[Component]
class ConcreteComponent
{
    public function __construct(public string $name = 'test')
    {
    }
}
