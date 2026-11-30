<?php

declare(strict_types=1);

namespace kuiper\integration\reflection\fixtures;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]
class SampleController
{
    #[GetMapping('/hello')]
    public function hello(): string
    {
        return 'Hello';
    }

    public function index(): array
    {
        return [];
    }
}
