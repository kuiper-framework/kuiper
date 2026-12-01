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

use kuiper\rpc\exception\JsonRpcServerException;
use kuiper\rpc\exception\RpcResponseException;
use kuiper\rpc\JsonRpcErrorCode;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\RpcResponseInterface;

abstract class AbstractJsonRpcCodec implements RequestCodecInterface, ResponseCodecInterface
{
    /**
     * JSON-RPC 协议版本.
     */
    public const JSONRPC_VERSION = '2.0';

    /**
     * v0.8 客户端请求里携带的扩展标记，服务端据此返回完整的 [返回值, ...out 参数].
     */
    public const EXTENDED_VERSION = '1.0';

    public function supports(string $protocol, string $serialization): bool
    {
        // $serialization 是序列化格式名（如 jsonrpc/tars），不是 JSON-RPC 协议版本；
        // 协议匹配由子类负责（Http/Tcp 各自限定），基类只判断序列化格式，
        // 子类忘记限定协议时 http/tcp 报文会被错误的 codec 编码
        return 'jsonrpc' === $serialization;
    }

    public function encodeRequest(RpcRequestInterface $request): \kuiper\rpc\transporter\message\TransportRequestInterface
    {
        $data = $this->buildJsonRpcData($request);
        $content = json_encode($data, JSON_THROW_ON_ERROR);

        return $this->createTransportRequest($request, $content);
    }

    public function decodeRequest(\kuiper\rpc\transporter\message\TransportRequestInterface $message): RpcRequestInterface
    {
        $data = json_decode($message->getContent(), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !isset($data['method'])) {
            throw new \InvalidArgumentException('Invalid JSON-RPC request');
        }

        return $this->parseJsonRpcRequest($data);
    }

    public function decodeResponse(\kuiper\rpc\transporter\message\TransportResponseInterface $message, ?RpcRequestInterface $request = null): RpcResponseInterface
    {
        if (null === $request) {
            throw new \InvalidArgumentException(get_class($this).' decodeResponse requires RpcRequestInterface');
        }
        $data = json_decode($message->getContent(), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Invalid JSON-RPC response');
        }

        /** @var array<string, mixed> $data */
        return $this->parseJsonRpcResponse($data, $request);
    }

    /**
     * @return array<mixed>
     */
    protected function buildJsonRpcData(RpcRequestInterface $request): array
    {
        $method = $request->getRpcMethod();

        return [
            'jsonrpc' => self::JSONRPC_VERSION,
            'method' => $method->getServiceLocator()->getName().'.'.$method->getMethodName(),
            // params 用 by-name 的 JSON 对象形式：JSON-RPC 2.0 规范允许
            // "Either by-position through an Array or by-name through an Object"，
            // kuiper 服务端 RpcArgumentValidator/RpcArgumentResolver 两种形式都支持；
            // TARS 协议覆写为位置数组
            'params' => $method->getArguments(),
            // int id: 0.8 服务端校验 is_int($id)，字符串 id 会被拒绝(ERROR_INVALID_REQUEST)
            'id' => random_int(1, PHP_INT_MAX),
        ];
    }

    /**
     * @return array<mixed>
     */
    protected function buildJsonRpcResponseData(RpcResponseInterface $message): array
    {
        $data = ['jsonrpc' => self::JSONRPC_VERSION];
        $error = $message->getError();
        if (null !== $error) {
            $errorPayload = [
                'code' => $error instanceof JsonRpcServerException
                    ? $error->getErrorCode()->value
                    : JsonRpcErrorCode::INTERNAL_ERROR->value,
                'message' => $error->getMessage(),
            ];
            $errorData = $error instanceof JsonRpcServerException ? $error->getErrorData() : null;
            if (null !== $errorData) {
                // error.data 是 JSON-RPC 2.0 error 对象的附加信息成员（如限流的 retry_after）
                $errorPayload['data'] = $errorData;
            }
            $data['error'] = $errorPayload;
        } else {
            $data['result'] = $message->getResult();
        }

        $id = $message->getRequest()->getAttribute('jsonrpc.id');
        if (null !== $id) {
            $data['id'] = $id;
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function parseJsonRpcResponse(array $data, RpcRequestInterface $request): RpcResponseInterface
    {
        if (isset($data['error'])) {
            $errorDetail = $data['error'];
            if (!is_array($errorDetail)) {
                $errorDetail = [];
            }
            $rawMessage = $errorDetail['message'] ?? 'Unknown error';
            $rawCode = $errorDetail['code'] ?? -32603;
            $errorMessage = is_string($rawMessage) ? $rawMessage : 'Unknown error';
            $errorCode = is_int($rawCode) ? $rawCode : -32603;
            $errorData = $errorDetail['data'] ?? null;
            $error = new RpcResponseException($errorCode, $errorData, $errorMessage, $errorCode);

            return new RpcResponse($request, [], $error);
        }

        $result = $data['result'] ?? [];
        if (!is_array($result)) {
            // JSON-RPC 允许 result 为任意类型，标量包装成单个返回值（null 已由 ?? 归为空结果）
            $result = [$result];
        }

        return new RpcResponse($request, $result);
    }

    /**
     * Parse a JSON-RPC request into a RpcRequest.
     *
     * @param array<mixed> $data
     */
    protected function parseJsonRpcRequest(array $data): RpcRequestInterface
    {
        $fullMethod = $data['method'] ?? '';
        if (!is_string($fullMethod)) {
            throw new \InvalidArgumentException('Invalid JSON-RPC method');
        }
        $params = $data['params'] ?? [];
        $lastDot = strrpos($fullMethod, '.');
        // JSON-RPC method 的格式为 "service.method"，
        // 也支持 "ns:service:version.method" 以便精确定位版本
        $servicePath = false !== $lastDot ? substr($fullMethod, 0, $lastDot) : $fullMethod;
        $methodName = false !== $lastDot ? substr($fullMethod, $lastDot + 1) : $fullMethod;

        $namespace = '';
        $version = '1.0';
        $serviceName = $servicePath;
        $parts = explode(':', $servicePath);
        if (3 === count($parts)) {
            // ns:service:version
            [$namespace, $serviceName, $version] = $parts;
        } elseif (2 === count($parts)) {
            // service:version
            [$serviceName, $version] = $parts;
        }
        $serviceLocator = new \kuiper\rpc\message\ServiceLocatorImpl($serviceName, $namespace, $version);
        $rpcMethod = new \kuiper\rpc\message\RpcMethod(
            $fullMethod,
            $serviceLocator,
            $methodName,
            is_array($params) ? $params : []
        );

        $request = new \kuiper\rpc\message\RpcRequest($rpcMethod);
        if (array_key_exists('id', $data)) {
            $request = $request->withAttribute('jsonrpc.id', $data['id']);
        }

        return $request;
    }

    /**
     * Create a transport request from the RPC request and encoded content.
     */
    abstract protected function createTransportRequest(RpcRequestInterface $request, string $content): \kuiper\rpc\transporter\message\TransportRequestInterface;
}
