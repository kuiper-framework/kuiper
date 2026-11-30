<?php

declare(strict_types=1);

namespace kuiper\di\tests\fixtures\BeanAwareInjection;

interface NoParametersInterface
{
    public function setService(): void;
}
