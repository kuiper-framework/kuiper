<?php

declare(strict_types=1);

namespace kuiper\di\tests\fixtures\configuration;

use kuiper\di\attribute\Configuration;
use kuiper\di\attribute\Bean;
use kuiper\di\DefinitionConfiguration;
use kuiper\di\tests\fixtures\BeanAwareInjection\ServiceInterface;

#[Configuration]
class TestConfiguration1 implements DefinitionConfiguration
{
    public function getDefinitions(): array
    {
        return [
            'test1' => 'value1',
        ];
    }

    #[Bean('customBean')]
    public function customBean(): ServiceInterface
    {
        return new class () implements ServiceInterface {
        };
    }
}
