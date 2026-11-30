<?php

namespace kuiper\di\fixtures;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;

class BeanAwareFoo implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function getLogger(): ?LoggerInterface
    {
        return $this->logger;
    }
}
