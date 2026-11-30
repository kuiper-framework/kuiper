<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

/**
 * 用于循环依赖测试的服务类 A.
 */
class CircularServiceA
{
    public function __construct(
        private readonly CircularServiceB $serviceB
    ) {
    }

    public function getServiceB(): CircularServiceB
    {
        return $this->serviceB;
    }
}
