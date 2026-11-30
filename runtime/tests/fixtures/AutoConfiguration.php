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
 * 自动装配清单里的配置类（由 composer.json 的 extra.kuiper 声明）.
 */
class AutoConfiguration implements DefinitionConfiguration
{
    /**
     * 记录装配次数，用于验证同一配置类不会被重复注册.
     */
    public static int $invocations = 0;

    public function getDefinitions(): array
    {
        ++self::$invocations;

        return [];
    }

    #[Bean('shared')]
    public function shared(): string
    {
        return 'auto';
    }
}
