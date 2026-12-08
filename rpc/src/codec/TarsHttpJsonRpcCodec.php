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
use kuiper\rpc\JsonRpcErrorCode;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\transporter\message\HttpTransportResponse;
use kuiper\rpc\transporter\message\TransportRequestInterface;
use kuiper\rpc\transporter\message\TransportResponseInterface;

/**
 * TARS RPC 在 HTTP 上的报文格式.
 *
 * TARS 的 rpc 协议并不完全符合 JSON-RPC 2.0 规范，这里按 TARS 语义定制：
 *
 *  - **位置参数**：请求的 `params` 是位置数组（`["1.1.1.1"]`），不是按参数名的对象。
 *  - **多返回值**：`result` 不是 JSON-RPC 的单值，而是 `[返回值, ...out 参数]`。
 *    只有一个返回值时直接输出该值。
 *  - **多输出参数（out 参数）**：TARS 用引用参数（`&$errorMsg`、`&$count`）表达多输出，
 *    服务端把方法返回值与各 out 参数一起回传，客户端代理再用解构回填给调用方。
 *    启用 out 参数时服务端按参数名返回：`{"": 返回值, "errorMsg": ..., "count": ...}`，
 *    也兼容按位置返回的 `[返回值, out1, out2]`。
 *  - **二进制字段（vector<byte>）**：TARS 生成的结构体用
 *    {@see \kuiper\serializer\BinaryString} 承载二进制，JSON 中以 base64 字符串传输。
 *  - **业务错误码**：`error.code` 使用业务异常的 code（如 `1011400`），而非 JSON-RPC 标准码。
 *    异常码不是 int 时（PDOException 的 code 是 SQLSTATE 字符串）不抛 TypeError：
 *    数字串转成 int，其余字符串原样透传。
 *
 *  - **@extended**：请求中携带的 `@extended` 原样回显到响应，供客户端透传上下文。
 *
 * 需要严格 JSON-RPC 2.0 语义（`params` 按名、`result` 为单值、标准错误码）时使用
 * {@see HttpJsonRpcCodec}。客户端通过 `#[RpcClient(serialization: 'tars')]` 选用本 codec。
 */
class TarsHttpJsonRpcCodec extends HttpJsonRpcCodec
{
    private const SERIALIZATIONS = ['tars'];

    /**
     * 进程级静态自增作请求 id：与父类 random_int(1, PHP_INT_MAX) 的随机 id
     * 语义不同，多进程/重启后 id 会重复；v0.8 服务端仅弱关联使用 id
     * （用于错误响应对应请求），不依赖其全局唯一性.
     */
    private static int $sequence = 0;

    /**
     * 是否是 TARS 报文格式的名称.
     */
    public static function isTarsSerialization(string $serialization): bool
    {
        return in_array($serialization, self::SERIALIZATIONS, true);
    }

    /**
     * {@inheritdoc}
     *
     * 除 `jsonrpc` 外也接受 TARS 的别称，便于客户端按 serialization 选择 codec。
     */
    public function supports(string $protocol, string $serialization): bool
    {
        return in_array($protocol, ['http', 'https'], true)
            && ('jsonrpc' === $serialization || self::isTarsSerialization($serialization));
    }

    public function decodeRequest(TransportRequestInterface $message): RpcRequestInterface
    {
        $request = parent::decodeRequest($message);

        $data = json_decode($message->getContent(), true, 512, JSON_THROW_ON_ERROR);
        if (is_array($data) && array_key_exists('@extended', $data)) {
            $request = $request->withAttribute('jsonrpc.extended', $data['@extended']);
        }

        return $request;
    }

    /**
     * 本 codec 下带 @extended 是正常协议，关掉父类的 v0.8 误配探测.
     */
    protected function isV08ClientFeatureProbeSupported(): bool
    {
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildJsonRpcData(RpcRequestInterface $request): array
    {
        $data = parent::buildJsonRpcData($request);

        // TARS 的 params 是位置参数；out 参数由代理剔除，不会出现在实参里
        $arguments = $request->getRpcMethod()->getArguments();
        $data['params'] = array_is_list($arguments) ? $arguments : array_values($arguments);

        $data['@extended'] = $request->getAttribute('jsonrpc.extended', self::EXTENDED_VERSION);

        // v0.8 服务端要求请求 id 是整数
        $data['id'] = ++self::$sequence;

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function parseJsonRpcResponse(array $data, RpcRequestInterface $request): RpcResponseInterface
    {
        // 服务端是否回显 @extended 决定 result 的形态：
        // 回显 → result 是完整的 [返回值, ...out 参数]；不回显 → result 是单个返回值
        $request = $request->withAttribute('jsonrpc.extended', $data['@extended'] ?? null);

        if (isset($data['error'])) {
            return parent::parseJsonRpcResponse($data, $request);
        }

        return new RpcResponse($request, $this->parseResult($data['result'] ?? null, $request));
    }

    public function encodeResponse(RpcResponseInterface $message): TransportResponseInterface
    {
        $request = $message->getRequest();
        $extended = $request->getAttribute('jsonrpc.extended');
        $error = $message->getError();

        if (null !== $error) {
            // v0.8 客户端不检查 HTTP 状态码，直接解析响应体里的 error；
            // data 是 base64 的异常信息，客户端反序列化后会抛出原始异常
            $body = [
                'jsonrpc' => self::JSONRPC_VERSION,
                'id' => $request->getAttribute('jsonrpc.id'),
                'error' => [
                    'code' => $this->resolveErrorCode($error),
                    'message' => $error->getMessage(),
                    'data' => $this->encodeException($error),
                ],
            ];
        } elseif (null !== $extended) {
            // 带 @extended 的请求返回完整的 [返回值, ...out 参数]，并原样回显 @extended
            $body = [
                '@extended' => $extended,
                'jsonrpc' => self::JSONRPC_VERSION,
                'id' => $request->getAttribute('jsonrpc.id'),
                'result' => $message->getResult(),
            ];
        } else {
            // 其余客户端（严格 JSON-RPC 2.0）：result 是单值
            $body = [
                'jsonrpc' => self::JSONRPC_VERSION,
                'id' => $request->getAttribute('jsonrpc.id'),
                'result' => $this->unwrapFirstResult($message->getResult()),
            ];
        }

        return new HttpTransportResponse(
            200,
            json_encode($body, JSON_THROW_ON_ERROR)."\r\n",
            ['Content-Type' => 'application/json']
        );
    }

    /**
     * 返回方法的第一个返回值（v0.8 服务端取 result[0] 的行为）.
     *
     * @param array<mixed> $result
     */
    private function unwrapFirstResult(array $result): mixed
    {
        if ([] === $result) {
            return null;
        }

        return $result[0] ?? $result[''] ?? null;
    }

    /**
     * v0.8 客户端会把 error.data 反序列化成异常对象后抛出.
     */
    private function encodeException(\Throwable $error): string
    {
        return base64_encode(json_encode([
            'class' => get_class($error),
            'message' => $error->getMessage(),
            'code' => $error->getCode(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * 把响应的 result 还原成内部的 [返回值, ...out 参数].
     *
     * - 请求带 @extended（TARS 客户端与 v0.8 客户端）：服务端返回的就是完整数组，原样保留
     * - 按参数名返回：{"": 返回值, "errorMsg": ...}，原样保留
     * - 其余情况是单个返回值（或方法本身返回的数组），包成单元素数组
     *
     * @return array<int|string, mixed>
     */
    private function parseResult(mixed $result, RpcRequestInterface $request): array
    {
        if ($this->isExtendedProtocol($request) && is_array($result)) {
            return $result;
        }

        if (!is_array($result)) {
            // 标量返回值包装成单个返回值；null 表示没有返回值
            return null === $result ? [] : [$result];
        }

        if (array_key_exists('', $result)) {
            // 按参数名返回的 out 参数：{"": 返回值, "errorMsg": ...}
            return $result;
        }

        // 其余情况（对象、或方法本身返回的数组）都是单个返回值
        return [$result];
    }

    /**
     * 请求是否使用 @extended 协议（客户端请求里带，服务端响应里会回显）.
     */
    private function isExtendedProtocol(RpcRequestInterface $request): bool
    {
        return null !== $request->getAttribute('jsonrpc.extended');
    }

    /**
     * TARS 用业务错误码传递失败原因，标准 JSON-RPC 码仅在业务码缺失时兜底.
     *
     * 错误码不一定是 int：PDOException 的 code 是 SQLSTATE 字符串（如 '42S02'），
     * 直接返回会撞 `int` 返回类型抛 TypeError，整个错误响应被上层兜底成
     * Internal error（业务码与异常信息全丢）。非 int 码按 {@see normalizeErrorCode}
     * 处理；int 码（含 0 兜底）的行为不变。
     *
     * @return int|string
     */
    private function resolveErrorCode(\Throwable $error): int|string
    {
        if ($error instanceof JsonRpcServerException) {
            $previous = $error->getPrevious();
            if (null !== $previous && 0 !== $previous->getCode()) {
                return $this->normalizeErrorCode($previous->getCode());
            }

            return $error->getErrorCode()->value;
        }

        return 0 !== $error->getCode() ? $this->normalizeErrorCode($error->getCode()) : JsonRpcErrorCode::INTERNAL_ERROR->value;
    }

    /**
     * 把异常的错误码规整成可放进 `error.code` 的值.
     *
     * - int：原样返回（业务错误码透传语义不变）
     * - 可无损转成 int 的数字串（SQLSTATE '23000'、'HY000' 等）：转成 int，
     *   客户端仍能按数字码判别
     * - 其余非空字符串（'42S02' 等）：原样透传为字符串码，保留可判别信息
     * - 空串等不带可判别信息的值：与 int 0 一致，按「业务码缺失」兜底
     */
    private function normalizeErrorCode(mixed $code): int|string
    {
        if (is_int($code)) {
            return $code;
        }
        if (is_string($code) && '' !== $code) {
            return is_numeric($code) && (string) (int) $code === $code ? (int) $code : $code;
        }

        return JsonRpcErrorCode::INTERNAL_ERROR->value;
    }
}
