<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

/**
 * 用于循环依赖测试的服务类 B.
 */
class CircularServiceB
{
    public function __construct(
        private readonly CircularServiceA $serviceA
    ) {
    }

    public function getServiceA(): CircularServiceA
    {
        return $this->serviceA;
    }
}
