<?php

declare(strict_types=1);

namespace kuiper\rpc\codec;

use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\transporter\message\HttpTransportResponse;
use PHPUnit\Framework\TestCase;

/**
 * JSON-RPC 的 result 允许是任意类型，标量必须作为单个返回值保留，不能被静默丢弃。
 */
class JsonRpcScalarResultTest extends TestCase
{
    private HttpJsonRpcCodec $codec;

    private RpcRequest $request;

    protected function setUp(): void
    {
        $this->codec = new HttpJsonRpcCodec();
        $this->request = new RpcRequest(
            new RpcMethod('demo.DemoService', new ServiceLocatorImpl('demo.DemoService', 'demo.DemoService', '1.0.0'), 'answer', [])
        );
    }

    public function testScalarIntResultIsWrappedAsSingleReturnValue(): void
    {
        $response = $this->codec->decodeResponse($this->transportResponse('{"jsonrpc":"2.0","id":1,"result":42}'), $this->request);

        $this->assertSame([42], $response->getResult());
    }

    public function testScalarStringResultIsWrappedAsSingleReturnValue(): void
    {
        $response = $this->codec->decodeResponse($this->transportResponse('{"jsonrpc":"2.0","id":1,"result":"ok"}'), $this->request);

        $this->assertSame(['ok'], $response->getResult());
    }

    public function testFalseResultIsNotConfusedWithEmptyResult(): void
    {
        $response = $this->codec->decodeResponse($this->transportResponse('{"jsonrpc":"2.0","id":1,"result":false}'), $this->request);

        $this->assertSame([false], $response->getResult());
    }

    public function testNullResultStaysEmpty(): void
    {
        $response = $this->codec->decodeResponse($this->transportResponse('{"jsonrpc":"2.0","id":1,"result":null}'), $this->request);

        $this->assertSame([], $response->getResult());
    }

    public function testArrayResultIsPassedThrough(): void
    {
        $response = $this->codec->decodeResponse($this->transportResponse('{"jsonrpc":"2.0","id":1,"result":[{"id":1}]}'), $this->request);

        $this->assertSame([['id' => 1]], $response->getResult());
    }

    private function transportResponse(string $content): HttpTransportResponse
    {
        return new HttpTransportResponse(200, $content, ['Content-Type' => 'application/json']);
    }
}
