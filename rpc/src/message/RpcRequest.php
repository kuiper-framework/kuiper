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

use kuiper\rpc\transporter\Endpoint;

class RpcRequest implements RpcRequestInterface
{
    /**
     * @param array<mixed> $attributes 请求属性，用于中间件传递上下文
     */
    public function __construct(
        private RpcMethodInterface $rpcMethod,
        private array $attributes = [],
        private ?Endpoint $endpoint = null,
    ) {
    }

    public function getRpcMethod(): RpcMethodInterface
    {
        return $this->rpcMethod;
    }

    /**
     * @phpstan-return static
     */
    public function withRpcMethod(RpcMethodInterface $rpcMethod): static
    {
        // @phpstan-ignore new.static
        return new static($rpcMethod, $this->attributes, $this->endpoint);
    }

    public function getEndpoint(): ?Endpoint
    {
        return $this->endpoint;
    }

    /**
     * @phpstan-return static
     */
    public function withEndpoint(Endpoint $endpoint): static
    {
        // @phpstan-ignore new.static
        return new static($this->rpcMethod, $this->attributes, $endpoint);
    }

    /**
     * @return array<mixed>
     */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    public function getAttribute(string $name, mixed $default = null): mixed
    {
        return $this->attributes[$name] ?? $default;
    }

    /**
     * @phpstan-return static
     */
    public function withAttribute(string $name, mixed $value): static
    {
        // @phpstan-ignore new.static
        return new static($this->rpcMethod, $this->attributes + [$name => $value], $this->endpoint);
    }
}
