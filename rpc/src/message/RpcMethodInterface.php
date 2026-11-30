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

interface RpcMethodInterface
{
    public function getTarget(): object|string;

    public function getTargetClass(): string;

    public function getServiceLocator(): ServiceLocatorInterface;

    public function getMethodName(): string;

    /**
     * @return array<mixed>
     */
    public function getArguments(): array;

    /**
     * @param array<mixed> $args
     */
    public function withArguments(array $args): static;

    /**
     * @return array<mixed>
     */
    public function getResult(): array;

    /**
     * @param array<mixed> $result
     */
    public function withResult(array $result): static;
}
