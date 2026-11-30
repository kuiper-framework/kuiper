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

namespace kuiper\rpc\server;

use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\exception\UnsupportedTransportException;
use kuiper\rpc\transporter\message\HttpTransportRequest;
use kuiper\rpc\transporter\message\TcpTransportRequest;
use kuiper\rpc\transporter\message\TransportRequestInterface;
use kuiper\rpc\transporter\message\TransportResponseInterface;

/**
 * RPC 服务端编排器.
 *
 * 当前仅支持 JSON-RPC 序列化；传输层支持 HTTP 和 TCP。
 */
final class RpcServer
{
    private const PROTOCOL_HTTP = 'http';
    private const PROTOCOL_TCP = 'tcp';
    private const SERIALIZATION_JSONRPC = 'jsonrpc';

    public function __construct(
        private readonly CodecRegistry $codecRegistry,
        private readonly ServerRequestHandlerInterface $requestHandler,
    ) {
    }

    public function handle(TransportRequestInterface $transportRequest): TransportResponseInterface
    {
        $protocol = $this->detectProtocol($transportRequest);
        $serialization = $this->detectSerialization();

        $codec = $this->codecRegistry->getCodec($protocol, $serialization);
        $rpcRequest = $codec->decodeRequest($transportRequest);
        $rpcResponse = $this->requestHandler->handle($rpcRequest);

        return $codec->encodeResponse($rpcResponse);
    }

    private function detectProtocol(TransportRequestInterface $request): string
    {
        if ($request instanceof HttpTransportRequest) {
            return self::PROTOCOL_HTTP;
        }
        if ($request instanceof TcpTransportRequest) {
            return self::PROTOCOL_TCP;
        }

        throw new UnsupportedTransportException('Unsupported transport request: '.get_debug_type($request));
    }

    private function detectSerialization(): string
    {
        return self::SERIALIZATION_JSONRPC;
    }
}
