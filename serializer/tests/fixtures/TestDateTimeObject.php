<?php

declare(strict_types=1);

namespace kuiper\serializer\fixtures;

class TestDateTimeObject
{
    public function __construct(
        public readonly \DateTimeInterface $dateTime,
        public readonly TestEnum $enum
    ) {
    }
}
