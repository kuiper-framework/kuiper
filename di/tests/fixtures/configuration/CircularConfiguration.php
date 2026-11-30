<?php

declare(strict_types=1);

namespace kuiper\di\tests\fixtures\configuration;

use kuiper\di\DefinitionConfiguration;

#[Configuration(dependsOn: [CircularConfiguration2::class])]
class CircularConfiguration implements DefinitionConfiguration
{
    public function getDefinitions(): array
    {
        return [];
    }
}
