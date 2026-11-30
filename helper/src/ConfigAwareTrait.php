<?php

declare(strict_types=1);

namespace kuiper\helper;

trait ConfigAwareTrait
{
    protected ConfigInterface $config;

    public function setConfig(ConfigInterface $config): void
    {
        $this->config = $config;
    }
}
