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

namespace kuiper\rpc\client\middleware;

use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;
use kuiper\serializer\NormalizerInterface;

class NormalizeArguments implements MiddlewareInterface
{
    public function __construct(
        private readonly ?NormalizerInterface $normalizer = null,
    ) {
    }

    public function process(RpcRequestInterface $request, RpcRequestHandlerInterface $handler): RpcResponseInterface
    {
        if (null === $this->normalizer) {
            return $handler->handle($request);
        }

        $arguments = $request->getRpcMethod()->getArguments();
        $normalized = $this->normalizer->normalize($arguments);
        if (!is_array($normalized)) {
            $normalized = $arguments;
        }
        if ($normalized !== $arguments) {
            $request = $request->withRpcMethod(
                $request->getRpcMethod()->withArguments($normalized)
            );
        }

        return $handler->handle($request);
    }
}
