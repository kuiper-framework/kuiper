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
use kuiper\rpc\transporter\message\HttpTransportRequest;
use kuiper\rpc\transporter\message\HttpTransportResponse;
use kuiper\rpc\transporter\message\TransportRequestInterface;
use kuiper\rpc\transporter\message\TransportResponseInterface;

class HttpJsonRpcCodec extends AbstractJsonRpcCodec
{
    /**
     * W3C Trace Context 传播头：编码时从 RpcRequest attribute 搬进
     * HTTP header，解码时反向搬回，供两端埋点中间件读写。
     */
    private const PROPAGATION_HEADERS = ['traceparent', 'tracestate', 'baggage'];

    public function supports(string $protocol, string $serialization): bool
    {
        // HTTP 与 HTTPS（tls 配置）是同一种报文格式
        return parent::supports($protocol, $serialization) && in_array($protocol, ['http', 'https'], true);
    }

    protected function createTransportRequest(string $content): TransportRequestInterface
    {
        return new HttpTransportRequest(
            'http://127.0.0.1:8080',
            'POST',
            $content,
            ['Content-Type' => 'application/json']
        );
    }

    public function encodeRequest(RpcRequestInterface $request): TransportRequestInterface
    {
        $endpoint = $request->getEndpoint();
        $uri = $endpoint ? (string) $endpoint : 'http://127.0.0.1:8080';
        $data = $this->buildJsonRpcData($request);
        $content = json_encode($data, JSON_THROW_ON_ERROR);

        return new HttpTransportRequest(
            $uri,
            'POST',
            $content,
            $this->extractPropagationHeaders($request->getAttributes()) + ['Content-Type' => 'application/json']
        );
    }

    public function encodeResponse(RpcResponseInterface $message): TransportResponseInterface
    {
        $content = json_encode($this->buildJsonRpcResponseData($message), JSON_THROW_ON_ERROR);

        return new HttpTransportResponse(200, $content, ['Content-Type' => 'application/json']);
    }

    public function decodeRequest(TransportRequestInterface $message): RpcRequestInterface
    {
        if (!$message instanceof HttpTransportRequest) {
            throw new \InvalidArgumentException('HttpJsonRpcCodec can only decode HttpTransportRequest');
        }
        $data = json_decode($message->getContent(), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !isset($data['method'])) {
            throw new \InvalidArgumentException('Invalid JSON-RPC request');
        }

        $request = $this->parseJsonRpcRequest($data);
        foreach (self::PROPAGATION_HEADERS as $name) {
            $value = $message->getHeaders()[$name] ?? null;
            $value = is_array($value) ? ($value[0] ?? null) : $value;
            if (is_string($value) && '' !== $value) {
                $request = $request->withAttribute($name, $value);
            }
        }

        return $request;
    }

    public function decodeResponse(TransportResponseInterface $message, ?RpcRequestInterface $request = null): RpcResponseInterface
    {
        if (!$message instanceof HttpTransportResponse) {
            throw new \InvalidArgumentException('HttpJsonRpcCodec can only decode HttpTransportResponse');
        }
        $data = json_decode($message->getContent(), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Invalid JSON-RPC response');
        }

        if (null === $request) {
            throw new \InvalidArgumentException('HttpJsonRpcCodec decodeResponse requires RpcRequestInterface');
        }
        $normalized = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }

        return $this->parseJsonRpcResponse($normalized, $request);
    }

    /**
     * 从 RpcRequest attributes 里挑出传播头（string => string 才有效），
     * 其余 attribute 不进 HTTP header.
     *
     * @param array<mixed> $attributes
     *
     * @return array<string, string>
     */
    private function extractPropagationHeaders(array $attributes): array
    {
        $headers = [];
        foreach (self::PROPAGATION_HEADERS as $name) {
            $value = $attributes[$name] ?? null;
            if (is_string($value) && '' !== $value) {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }
}
