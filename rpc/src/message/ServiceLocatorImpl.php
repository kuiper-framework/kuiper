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

namespace kuiper\rpc\message;

class ServiceLocatorImpl implements ServiceLocatorInterface, \Stringable
{
    public function __construct(
        private readonly string $name,
        private readonly string $namespace,
        private readonly string $version,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getNamespace(): string
    {
        return $this->namespace;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function equals(ServiceLocatorInterface $other): bool
    {
        return $this->name === $other->getName()
            && $this->namespace === $other->getNamespace()
            && $this->version === $other->getVersion();
    }

    public function __toString(): string
    {
        return $this->namespace.':'.$this->name.':'.$this->version;
    }
}
