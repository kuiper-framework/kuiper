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

class RpcMethod implements RpcMethodInterface
{
    /**
     * @param array<mixed> $result
     * @param array<mixed> $arguments
     */
    public function __construct(
        private object|string $target,
        private readonly ServiceLocatorInterface $serviceLocator,
        private readonly string $methodName,
        private array $arguments,
        private ?array $result = null,
    ) {
    }

    public function getTarget(): object|string
    {
        return $this->target;
    }

    public function getTargetClass(): string
    {
        return is_string($this->target) ? $this->target : get_class($this->target);
    }

    public function getServiceLocator(): ServiceLocatorInterface
    {
        return $this->serviceLocator;
    }

    public function getMethodName(): string
    {
        return $this->methodName;
    }

    /**
     * @return array<mixed>
     */
    public function getArguments(): array
    {
        return $this->arguments;
    }

    /**
     * @param array<mixed> $args
     */
    public function withArguments(array $args): static
    {
        $new = clone $this;
        $new->arguments = $args;

        return $new;
    }

    /**
     * @return array<mixed>
     */
    public function getResult(): array
    {
        return $this->result ?? [];
    }

    /**
     * @param array<mixed> $result
     */
    public function withResult(array $result): static
    {
        $new = clone $this;
        $new->result = $result;

        return $new;
    }
}
