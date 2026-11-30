<?php

declare(strict_types=1);

namespace kuiper\di\tests\fixtures\configuration;

use kuiper\di\DefinitionConfiguration;

class InvalidConfiguration implements DefinitionConfiguration
{
    public function getDefinitions(): array
    {
        return [];
    }
}
