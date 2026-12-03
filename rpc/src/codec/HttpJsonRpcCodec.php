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
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

class HttpJsonRpcCodec extends AbstractJsonRpcCodec implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * W3C Trace Context 传播头：编码时从 RpcRequest attribute 搬进
     * HTTP header，解码时反向搬回，供两端埋点中间件读写。
     */
    private const PROPAGATION_HEADERS = ['traceparent', 'tracestate', 'baggage'];

    /**
     * 误配探测是否已告警过：同一进程只提示一次，避免高频请求刷爆日志.
     */
    private bool $alreadyWarned = false;

    public function supports(string $protocol, string $serialization): bool
    {
        // HTTP 与 HTTPS（tls 配置）是同一种报文格式
        return parent::supports($protocol, $serialization) && in_array($protocol, ['http', 'https'], true);
    }

    protected function createTransportRequest(RpcRequestInterface $request, string $content): TransportRequestInterface
    {
        $endpoint = $request->getEndpoint();
        if (null === $endpoint) {
            // 静默回退 127.0.0.1:8080 会把请求发往本机（如 fallback 路径构造的
            // RpcRequestFactory 没有 endpoint），必须显式报配置错误
            throw new \InvalidArgumentException('HTTP RPC request requires an endpoint, none configured');
        }

        return new HttpTransportRequest(
            (string) $endpoint,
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

        $this->warnIfV08ClientRequest($data);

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

    /**
     * 本 codec 是否启用 v0.8 客户端特征探测.
     *
     * 子类（{@see TarsHttpJsonRpcCodec}）下 `@extended` 是正常协议，
     * 覆写返回 false 可关闭探测。
     */
    protected function isV08ClientFeatureProbeSupported(): bool
    {
        return true;
    }

    /**
     * 探测「服务端配成严格 JSON-RPC 2.0，但对端是 v0.8 / TARS 客户端」的误配并告警.
     *
     * kuiper 的 jsonrpc 客户端（本 {@see AbstractJsonRpcCodec::buildJsonRpcData}）
     * 从不输出 `@extended`，只有 v0.8 客户端与 {@see TarsHttpJsonRpcCodec} 会带。
     * 因此在本 codec（= 服务端显式 `RPC_SERVER_CODEC=json`）收到带 `@extended`
     * 的请求，就能确定对端要的是 TARS 报文：服务端会按严格 JSON-RPC 响应
     * （result 为单值/非数组包对象），v0.8 客户端不会报错，只会静默拿到空字段——
     * 这是最难察觉的失败模式（互操作验证报告 §7）。
     *
     * 只告警不阻断：纯 json 部署是合法形态，且服务端不该替客户端做协议决策。
     * 同一 codec 实例只告警一次，避免高频请求刷爆日志。
     *
     * @param array<mixed> $data 已解码的请求体
     */
    private function warnIfV08ClientRequest(array $data): void
    {
        if ($this->alreadyWarned
            || !$this->isV08ClientFeatureProbeSupported()
            || !array_key_exists('@extended', $data)) {
            return;
        }
        $this->alreadyWarned = true;

        $this->logger?->warning(
            '检测到 v0.8 客户端特征（请求带 @extended）但服务端 codec=json，'
            .'响应将无法被客户端解析（字段为空但不报错），请设置 RPC_SERVER_CODEC=tars',
            ['method' => is_string($data['method'] ?? null) ? $data['method'] : null]
        );
    }
}
