<?php

declare(strict_types=1);

namespace kuiper\di\tests\fixtures\BeanAwareInjection;

interface MultipleMethodsInterface
{
    public function setService(ServiceInterface $service): void;

    public function setAnother(AnotherInterface $another): void;
}
