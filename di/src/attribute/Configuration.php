<?php

declare(strict_types=1);

namespace kuiper\di\attribute;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class Configuration extends Component
{
    /**
     * Configuration constructor.
     *
     * @param string[] $dependsOn
     */
    public function __construct(private readonly array $dependsOn = [])
    {
    }

    /**
     * @return string[]
     */
    public function getDependsOn(): array
    {
        return $this->dependsOn;
    }
}
