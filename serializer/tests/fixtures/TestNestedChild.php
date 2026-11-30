<?php

declare(strict_types=1);

namespace kuiper\serializer\fixtures;

class TestNestedChild
{
    public function __construct(
        public readonly string $foo
    ) {
    }
}
