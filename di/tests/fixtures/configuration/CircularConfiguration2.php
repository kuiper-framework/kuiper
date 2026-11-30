<?php

declare(strict_types=1);

namespace kuiper\di\tests\fixtures\configuration;

use kuiper\di\DefinitionConfiguration;

#[Configuration(dependsOn: [CircularConfiguration::class])]
class CircularConfiguration2 implements DefinitionConfiguration
{
    public function getDefinitions(): array
    {
        return [];
    }
}
