<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

/**
 * 循环依赖测试配置类 B.
 */
#[Configuration]
class CircularConfigurationB
{
    #[Bean]
    public function circularServiceB(CircularServiceA $serviceA): CircularServiceB
    {
        return new CircularServiceB($serviceA);
    }
}
