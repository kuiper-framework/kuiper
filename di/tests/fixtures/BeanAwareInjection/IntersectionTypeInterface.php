<?php

declare(strict_types=1);

namespace kuiper\di\tests\fixtures\BeanAwareInjection;

interface IntersectionTypeInterface
{
    public function setService(ServiceInterface&\Countable $service): void;
}
