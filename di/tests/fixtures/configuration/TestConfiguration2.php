<?php

declare(strict_types=1);

namespace kuiper\di\tests\fixtures\configuration;

use kuiper\di\DefinitionConfiguration;

#[Configuration(dependsOn: [TestConfiguration1::class])]
class TestConfiguration2 implements DefinitionConfiguration
{
    public function getDefinitions(): array
    {
        return [
            'test2' => 'value2',
        ];
    }
}
