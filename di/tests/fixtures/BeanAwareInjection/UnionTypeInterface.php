<?php

declare(strict_types=1);

namespace kuiper\di\tests\fixtures\BeanAwareInjection;

interface UnionTypeInterface
{
    public function setService(string|int $service): void;
}
