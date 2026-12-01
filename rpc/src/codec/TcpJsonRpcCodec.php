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

namespace kuiper\rpc\codec;

use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\transporter\message\TcpTransportRequest;
use kuiper\rpc\transporter\message\TcpTransportResponse;
use kuiper\rpc\transporter\message\TransportRequestInterface;
use kuiper\rpc\transporter\message\TransportResponseInterface;

class TcpJsonRpcCodec extends AbstractJsonRpcCodec
{
    public function supports(string $protocol, string $serialization): bool
    {
        return parent::supports($protocol, $serialization) && 'tcp' === $protocol;
    }

    public function encodeResponse(RpcResponseInterface $message): TransportResponseInterface
    {
        $content = json_encode($this->buildJsonRpcResponseData($message), JSON_THROW_ON_ERROR);

        return new TcpTransportResponse($content);
    }

    protected function createTransportRequest(RpcRequestInterface $request, string $content): TransportRequestInterface
    {
        return new TcpTransportRequest($content);
    }
}
