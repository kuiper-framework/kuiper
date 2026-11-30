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

interface RpcResponseInterface
{
    public function getRequest(): RpcRequestInterface;

    /**
     * @return array<mixed>
     */
    public function getResult(): array;

    /**
     * @param array<mixed> $result
     */
    public function withResult(array $result): static;

    public function getError(): ?\Throwable;

    public function withError(\Throwable $error): static;
}
