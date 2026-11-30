<?php

declare(strict_types=1);

namespace kuiper\web\test\fixtures;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]
class TestController
{
    #[GetMapping('/test')]
    public function testAction()
    {
        return ['test' => 'data'];
    }

    #[GetMapping('/users')]
    public function listUsers()
    {
        return ['users' => []];
    }
}
