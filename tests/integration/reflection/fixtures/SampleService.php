<?php

declare(strict_types=1);

namespace kuiper\integration\reflection\fixtures;

use kuiper\di\attribute\Service;

#[Service]
class SampleService
{
    public function process(): void
    {
    }
}
