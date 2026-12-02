<?php

declare(strict_types=1);

namespace kuiper\cache\fixture\cacheable;

use kuiper\cache\attribute\Cacheable;

#[Cacheable]
class CacheableDto implements CacheableItemInterface
{
    public function __construct(
        public readonly string $id = 'c-1',
        public readonly string $name = 'cached',
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }
}
