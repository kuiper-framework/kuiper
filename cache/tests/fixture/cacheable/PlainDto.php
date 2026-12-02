<?php

declare(strict_types=1);

namespace kuiper\cache\fixture\cacheable;

class PlainDto implements CacheableItemInterface
{
    public function __construct(
        public readonly string $id = 'p-1',
        public readonly string $name = 'plain',
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }
}
