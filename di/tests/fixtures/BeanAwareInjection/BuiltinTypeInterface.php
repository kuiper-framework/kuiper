<?php

declare(strict_types=1);

namespace kuiper\di\tests\fixtures\BeanAwareInjection;

interface BuiltinTypeInterface
{
    public function setService(string $service): void;
}
