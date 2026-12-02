<?php

declare(strict_types=1);

namespace kuiper\cache\fixture\cacheable;

class PlainInnerDto
{
    public function __construct(
        public readonly string $value = 'inner',
    ) {
    }
}
