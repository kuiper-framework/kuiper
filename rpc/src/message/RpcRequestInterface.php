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

interface RpcRequestInterface
{
    public function getRpcMethod(): RpcMethodInterface;

    public function withRpcMethod(RpcMethodInterface $rpcMethod): static;

    public function getEndpoint(): ?Endpoint;

    public function withEndpoint(Endpoint $endpoint): static;

    /**
     * @return array<mixed>
     */
    public function getAttributes(): array;

    public function getAttribute(string $name, mixed $default = null): mixed;

    public function withAttribute(string $name, mixed $value): static;
}
