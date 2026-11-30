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

namespace kuiper\rpc\client;

use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\transporter\TransporterInterface;

class DefaultRpcRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly TransporterInterface $transporter,
        private readonly CodecRegistry $codecRegistry,
    ) {
    }

    public function handle(RpcRequestInterface $request): RpcResponseInterface
    {
        $endpoint = $request->getEndpoint();
        $protocol = null !== $endpoint ? $endpoint->getProtocol() : 'http';
        $serialization = $request->getAttribute('serialization', 'jsonrpc');
        if (!is_string($serialization)) {
            $serialization = 'jsonrpc';
        }

        $codec = $this->codecRegistry->getRequestCodec($protocol, $serialization);
        $responseCodec = $this->codecRegistry->getResponseCodec($protocol, $serialization);
        if (null === $codec) {
            throw new \RuntimeException("No request codec found for protocol '{$protocol}' and serialization '{$serialization}'");
        }
        if (null === $responseCodec) {
            throw new \RuntimeException("No response codec found for protocol '{$protocol}' and serialization '{$serialization}'");
        }

        $transportRequest = $codec->encodeRequest($request);
        $transportResponse = $this->transporter->send($transportRequest);

        return $responseCodec->decodeResponse($transportResponse, $request);
    }
}
