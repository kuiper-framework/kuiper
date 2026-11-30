<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

/**
 * 循环依赖测试配置类 A.
 */
#[Configuration]
class CircularConfigurationA
{
    #[Bean]
    public function circularServiceA(CircularServiceB $serviceB): CircularServiceA
    {
        return new CircularServiceA($serviceB);
    }
}
