<?php

declare(strict_types=1);

namespace kuiper\di\tests\fixtures\BeanAwareInjection;

interface NoTypeInterface
{
    public function setService($service): void;
}
