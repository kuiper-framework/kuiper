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

class RpcResponse implements RpcResponseInterface
{
    /**
     * @param array<mixed> $result
     */
    public function __construct(
        private readonly RpcRequestInterface $request,
        private readonly array $result = [],
        private readonly ?\Throwable $error = null,
    ) {
    }

    public function getRequest(): RpcRequestInterface
    {
        return $this->request;
    }

    public function getResult(): array
    {
        return $this->result;
    }

    /**
     * @phpstan-return static
     */
    public function withResult(array $result): static
    {
        return new static($this->request, $result, $this->error); // @phpstan-ignore new.static
    }

    public function getError(): ?\Throwable
    {
        return $this->error;
    }

    /**
     * @phpstan-return static
     */
    public function withError(\Throwable $error): static
    {
        return new static($this->request, $this->result, $error); // @phpstan-ignore new.static
    }
}
