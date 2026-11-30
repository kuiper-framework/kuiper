<?php

declare(strict_types=1);

namespace kuiper\di\attribute;

#[\Attribute(\Attribute::TARGET_CLASS)]
class Service extends Component
{
    public function __construct(
        ?string $value = null,
        private readonly ?string $description = null,
    ) {
        parent::__construct($value);
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }
}
