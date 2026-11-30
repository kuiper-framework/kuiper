<?php

declare(strict_types=1);

namespace kuiper\swoole\pool\fixtures;

interface TestInterface
{
    public function interfaceMethod(string $param): string;
}
