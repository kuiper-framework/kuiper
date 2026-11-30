<?php

declare(strict_types=1);

namespace kuiper\helper;

interface ConfigAwareInterface
{
    public function setConfig(ConfigInterface $config): void;
}
