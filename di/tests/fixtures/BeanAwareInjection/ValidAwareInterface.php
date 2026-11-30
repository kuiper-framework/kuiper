<?php

declare(strict_types=1);

namespace kuiper\di\tests\fixtures\BeanAwareInjection;

interface ValidAwareInterface
{
    public function setService(ServiceInterface $service): void;
}
