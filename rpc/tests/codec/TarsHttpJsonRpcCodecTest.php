<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\codec;

use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\codec\TarsHttpJsonRpcCodec;
use kuiper\rpc\exception\JsonRpcServerException;
use kuiper\rpc\exception\RpcResponseException;
use kuiper\rpc\JsonRpcErrorCode;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\transporter\Endpoint;
use kuiper\rpc\transporter\message\HttpTransportRequest;
use kuiper\rpc\transporter\message\HttpTransportResponse;
use PHPUnit\Framework\TestCase;

/**
 * TARS RPC 报文（与 kuiper v0.8 服务协议一致）：.
 *
 * - 请求：`{"id": 1, "jsonrpc": "2.0", "method": "Demo.query", "params": [...], "@extended": "1.0"}`
 * - 响应（带 @extended）：`{"@extended": "1.0", "jsonrpc": "2.0", "id": 1, "result": [返回值, ...out 参数]}`
 * - 响应（不带 @extended）：`{"jsonrpc": "2.0", "id": 1, "result": 返回值}`
 * - 错误：`{"jsonrpc": "2.0", "id": 1, "error": {"code": 业务码, "message": "...", "data": "base64"}}`
 *
 * 响应体以 \r\n 结尾（v0.8 的协议 EOF）。
 */
class TarsHttpJsonRpcCodecTest extends TestCase
{
    private TarsHttpJsonRpcCodec $codec;

    private RpcRequest $request;

    protected function setUp(): void
    {
        $this->codec = new TarsHttpJsonRpcCodec();
        // endpoint 缺失时编码请求会抛异常（不再静默回退 127.0.0.1:8080），fixture 必须带 endpoint
        $this->request = new RpcRequest(
            new RpcMethod('Demo', new ServiceLocatorImpl('Demo', '', '1.0'), 'query', ['ip' => '1.1.1.1']),
            [],
            Endpoint::fromString('http://127.0.0.1:8080/rpc')
        );
    }

    // --- 服务端：响应编码 ---

    public function testExtendedRequestReturnsFullResultArray(): void
    {
        // v0.8 客户端的请求总是带 @extended，服务端返回完整的 [返回值, ...out 参数]
        $request = $this->request->withAttribute('jsonrpc.extended', '1.0')->withAttribute('jsonrpc.id', 7);
        $content = $this->encode(new RpcResponse($request, [true, 'ok', 3]));

        $this->assertSame(['@extended', 'jsonrpc', 'id', 'result'], array_keys($content));
        $this->assertSame('1.0', $content['@extended']);
        $this->assertSame('2.0', $content['jsonrpc']);
        $this->assertSame(7, $content['id']);
        $this->assertSame([true, 'ok', 3], $content['result']);
    }

    public function testRequestWithoutExtendedReturnsBareResult(): void
    {
        $request = $this->request->withAttribute('jsonrpc.id', 7);
        $content = $this->encode(new RpcResponse($request, [['id' => 1]]));

        $this->assertSame(['jsonrpc', 'id', 'result'], array_keys($content));
        $this->assertSame(7, $content['id']);
        // 单个返回值：v0.8 取 result[0]
        $this->assertSame(['id' => 1], $content['result']);
    }

    public function testRequestWithoutExtendedTakesFirstResultOnly(): void
    {
        $content = $this->encode(new RpcResponse($this->request, [true, 'ok', 3]));

        $this->assertTrue($content['result']);
    }

    public function testResponseBodyEndsWithProtocolEof(): void
    {
        $transport = $this->codec->encodeResponse(new RpcResponse($this->request, [true]));

        $this->assertStringEndsWith("\r\n", (string) $transport->getContent());
    }

    public function testBusinessExceptionCodeIsPreserved(): void
    {
        $content = $this->encode(new RpcResponse($this->request, [], new \RuntimeException('biz', 1011400)));

        $this->assertSame(1011400, $content['error']['code']);
        $this->assertSame('biz', $content['error']['message']);
    }

    public function testBusinessCodeOfWrappedServerExceptionIsPreserved(): void
    {
        // 服务端把业务异常包装成 JsonRpcServerException(INTERNAL_ERROR)，TARS 报文要还原业务错误码
        $error = new JsonRpcServerException(JsonRpcErrorCode::INTERNAL_ERROR, 'invalid ip', new \RuntimeException('invalid ip', 1011401));
        $content = $this->encode(new RpcResponse($this->request, [], $error));

        $this->assertSame(1011401, $content['error']['code']);
        $this->assertSame('invalid ip', $content['error']['message']);
    }

    public function testErrorDataIsBase64EncodedException(): void
    {
        // v0.8 客户端会把 error.data 反序列化成异常对象后抛出
        $error = new \RuntimeException('invalid ip', 1011401);
        $content = $this->encode(new RpcResponse($this->request, [], $error));

        $this->assertArrayHasKey('data', $content['error']);
        $decoded = json_decode(base64_decode((string) $content['error']['data'], true), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(\RuntimeException::class, $decoded['class']);
        $this->assertSame('invalid ip', $decoded['message']);
        $this->assertSame(1011401, $decoded['code']);
    }

    public function testProtocolLevelErrorKeepsStandardCode(): void
    {
        $error = new JsonRpcServerException(JsonRpcErrorCode::METHOD_NOT_FOUND, 'not found', new \TypeError('bad args'));
        $content = $this->encode(new RpcResponse($this->request, [], $error));

        $this->assertSame(-32601, $content['error']['code']);
    }

    public function testExceptionWithoutCodeFallsBackToInternalError(): void
    {
        $content = $this->encode(new RpcResponse($this->request, [], new \RuntimeException('boom')));

        $this->assertSame(JsonRpcErrorCode::INTERNAL_ERROR->value, $content['error']['code']);
        $this->assertSame('boom', $content['error']['message']);
    }

    // --- PDOException：code 是 SQLSTATE 字符串（TODO #43） ---

    public function testPdoExceptionSqlStateCodeIsPassedThrough(): void
    {
        $error = self::pdoException('42S02', 'SQLSTATE[42S02]: Base table or view not found');
        $content = $this->encode(new RpcResponse($this->request, [], $error));

        // 不能抛 TypeError 退化成 Internal error，也不能把 SQLSTATE 降级成标准码
        $this->assertSame('42S02', $content['error']['code']);
        $this->assertSame('SQLSTATE[42S02]: Base table or view not found', $content['error']['message']);
        $decoded = json_decode(base64_decode((string) $content['error']['data'], true), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(\PDOException::class, $decoded['class']);
        $this->assertSame('42S02', $decoded['code']);
    }

    public function testPdoExceptionNumericSqlStateCodeIsPassedThroughAsInt(): void
    {
        $error = self::pdoException('23000', 'SQLSTATE[23000]: Integrity constraint violation');
        $content = $this->encode(new RpcResponse($this->request, [], $error));

        // 纯数字的 SQLSTATE 无损转成 int，0.9 客户端仍能按数字码判别
        $this->assertSame(23000, $content['error']['code']);
    }

    public function testPdoExceptionSqlStateCodeOfWrappedServerExceptionIsPassedThrough(): void
    {
        $error = new JsonRpcServerException(
            JsonRpcErrorCode::INTERNAL_ERROR,
            'db error',
            self::pdoException('42S02', 'SQLSTATE[42S02]: Base table or view not found')
        );
        $content = $this->encode(new RpcResponse($this->request, [], $error));

        $this->assertSame('42S02', $content['error']['code']);
        $this->assertSame('db error', $content['error']['message']);
    }

    public function testRealPdoExceptionIsNotDowngradedToInternalError(): void
    {
        if (!extension_loaded('pdo') || !in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is required');
        }

        try {
            (new \PDO('sqlite::memory:'))->query('SELECT * FROM no_such_table');
            $this->fail('expected PDOException');
        } catch (\PDOException $e) {
            $error = $e;
        }
        $this->assertIsString($error->getCode());

        $content = $this->encode(new RpcResponse($this->request, [], $error));

        $this->assertNotSame(JsonRpcErrorCode::INTERNAL_ERROR->value, $content['error']['code']);
        $this->assertSame($error->getCode(), $content['error']['code']);
        $this->assertSame($error->getMessage(), $content['error']['message']);
    }

    // --- 服务端：请求解码 ---

    public function testDecodeRequestKeepsExtendedField(): void
    {
        $request = $this->codec->decodeRequest($this->transportRequest('{"id":1,"jsonrpc":"2.0","method":"Demo.query","params":["1.1.1.1"],"@extended":"1.0"}'));

        $this->assertSame('1.0', $request->getAttribute('jsonrpc.extended'));
        $this->assertSame(['1.1.1.1'], $request->getRpcMethod()->getArguments());
    }

    // --- 客户端：请求编码 ---

    public function testEncodeRequestWithoutEndpointIsRejected(): void
    {
        // 原实现对缺失 endpoint 静默回退 http://127.0.0.1:8080，
        // fallback 路径构造的 RpcRequestFactory 没有 endpoint，请求会发往本机
        $request = new RpcRequest(new RpcMethod('Demo', new ServiceLocatorImpl('Demo', '', '1.0'), 'query', []));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires an endpoint');

        $this->codec->encodeRequest($request);
    }

    public function testClientRequestCarriesExtendedAndIntId(): void
    {
        $content = json_decode($this->codec->encodeRequest($this->request)->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('2.0', $content['jsonrpc']);
        $this->assertSame('Demo.query', $content['method']);
        // v0.8 服务端要求 id 是整数
        $this->assertIsInt($content['id']);
        // v0.8 客户端总是携带 @extended
        $this->assertSame('1.0', $content['@extended']);
        // params 是位置参数
        $this->assertSame(['1.1.1.1'], $content['params']);
    }

    // --- 客户端：响应解码 ---

    public function testClientParsesExtendedResultArray(): void
    {
        $request = $this->request->withAttribute('jsonrpc.extended', '1.0');
        $response = $this->codec->decodeResponse(
            $this->transportResponse('{"@extended":"1.0","jsonrpc":"2.0","id":1,"result":[{"country":"US"}]}'),
            $request
        );

        $this->assertSame([['country' => 'US']], $response->getResult());
    }

    public function testClientParsesExtendedOutParams(): void
    {
        $request = $this->request->withAttribute('jsonrpc.extended', '1.0');
        $response = $this->codec->decodeResponse(
            $this->transportResponse('{"@extended":"1.0","jsonrpc":"2.0","id":1,"result":[true,"ok",3]}'),
            $request
        );

        $this->assertSame([true, 'ok', 3], $response->getResult());
    }

    public function testClientParsesBareResult(): void
    {
        $response = $this->codec->decodeResponse(
            $this->transportResponse('{"jsonrpc":"2.0","id":1,"result":{"country":"US"}}'),
            $this->request
        );

        $this->assertSame([['country' => 'US']], $response->getResult());
    }

    public function testClientKeepsLegacyNamedResult(): void
    {
        // 兼容按参数名返回的旧实现：{"": 返回值, "errorMsg": ...}
        $response = $this->codec->decodeResponse(
            $this->transportResponse('{"jsonrpc":"2.0","id":1,"result":{"":true,"errorMsg":"ok"}}'),
            $this->request
        );

        $this->assertSame(['' => true, 'errorMsg' => 'ok'], $response->getResult());
    }

    public function testClientReceivesBusinessErrorCode(): void
    {
        $response = $this->codec->decodeResponse(
            $this->transportResponse('{"jsonrpc":"2.0","id":1,"error":{"code":1011401,"message":"IP地址不合法"}}'),
            $this->request
        );

        $error = $response->getError();
        $this->assertInstanceOf(RpcResponseException::class, $error);
        $this->assertSame(1011401, $error->getRpcCode());
        $this->assertSame('IP地址不合法', $error->getMessage());
    }

    // --- codec 选择 ---

    public function testSupports(): void
    {
        $this->assertTrue($this->codec->supports('http', 'jsonrpc'));
        $this->assertTrue($this->codec->supports('http', 'tars'));
        $this->assertFalse($this->codec->supports('tcp', 'tars'));
        $this->assertFalse($this->codec->supports('http', 'hessian'));
        // v08 / legacy-v08 别名已移除
        $this->assertFalse($this->codec->supports('http', 'v08'));
        $this->assertFalse($this->codec->supports('http', 'legacy-v08'));
    }

    public function testDefaultCodecOnlySupportsJsonRpc(): void
    {
        $codec = new HttpJsonRpcCodec();

        $this->assertTrue($codec->supports('http', 'jsonrpc'));
        $this->assertFalse($codec->supports('http', 'tars'));
    }

    // --- 辅助 ---

    /**
     * 构造 code 为 SQLSTATE 字符串的 PDOException.
     *
     * PDOException 的构造函数只接受 int 码，真实的 SQLSTATE 码由 PDO 内部
     * 直接写 protected $code；这里用反射复现同样的状态。
     */
    private static function pdoException(string $sqlState, string $message): \PDOException
    {
        $error = new \PDOException($message);
        (new \ReflectionProperty(\PDOException::class, 'code'))->setValue($error, $sqlState);

        return $error;
    }

    private function transportRequest(string $content): HttpTransportRequest
    {
        return new HttpTransportRequest('http://rpc.test/rpc', 'POST', $content, ['Content-Type' => 'application/json']);
    }

    private function transportResponse(string $content): HttpTransportResponse
    {
        return new HttpTransportResponse(200, $content, ['Content-Type' => 'application/json']);
    }

    /**
     * @return array<string, mixed>
     */
    private function encode(RpcResponse $response): array
    {
        $transport = $this->codec->encodeResponse($response);
        $this->assertInstanceOf(HttpTransportResponse::class, $transport);

        $body = (string) $transport->getContent();
        $this->assertStringEndsWith("\r\n", $body);

        $content = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($content);

        return $content;
    }
}
