<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\runtime\fixtures;

use kuiper\di\attribute\Bean;
use kuiper\di\DefinitionConfiguration;

/**
 * 应用 container.php 显式声明的配置类.
 */
class ExplicitConfiguration implements DefinitionConfiguration
{
    public function getDefinitions(): array
    {
        return [];
    }

    #[Bean('shared')]
    public function shared(): string
    {
        return 'explicit';
    }
}
