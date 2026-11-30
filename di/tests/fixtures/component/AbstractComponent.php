<?php

declare(strict_types=1);

namespace kuiper\di\tests\fixtures\component;

use kuiper\di\attribute\Component;

#[Component]
abstract class AbstractComponent
{
    abstract public function run(): void;
}
