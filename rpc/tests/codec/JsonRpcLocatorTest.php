<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\codec;

use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\transporter\message\HttpTransportRequest;
use PHPUnit\Framework\TestCase;

/**
 * 请求侧的服务定位必须与注册侧对齐：
 * 客户端发的是 "Service.method"，服务端要还原出同样的 name/namespace/version。
 */
class JsonRpcLocatorTest extends TestCase
{
    private HttpJsonRpcCodec $codec;

    protected function setUp(): void
    {
        $this->codec = new HttpJsonRpcCodec();
    }

    public function testServiceNameIsParsedWithoutNamespace(): void
    {
        $request = $this->decodeRequest('{"jsonrpc":"2.0","id":1,"method":"Demo.create","params":[]}');

        $locator = $request->getRpcMethod()->getServiceLocator();
        $this->assertSame('Demo', $locator->getName());
        $this->assertSame('', $locator->getNamespace());
        $this->assertSame('1.0', $locator->getVersion());
        $this->assertSame(':Demo:1.0', (string) $locator);
    }

    public function testServiceVersionCanBeRequestedExplicitly(): void
    {
        $request = $this->decodeRequest('{"jsonrpc":"2.0","id":1,"method":"Demo:2.0.create","params":[]}');

        $locator = $request->getRpcMethod()->getServiceLocator();
        $this->assertSame('Demo', $locator->getName());
        $this->assertSame('2.0', $locator->getVersion());
    }

    public function testNamespaceAndVersionCanBeRequestedExplicitly(): void
    {
        $request = $this->decodeRequest('{"jsonrpc":"2.0","id":1,"method":"demo:Demo:2.0.create","params":[]}');

        $locator = $request->getRpcMethod()->getServiceLocator();
        $this->assertSame('Demo', $locator->getName());
        $this->assertSame('demo', $locator->getNamespace());
        $this->assertSame('2.0', $locator->getVersion());
    }

    public function testLocatorMatchesRegistrationSide(): void
    {
        $request = $this->decodeRequest('{"jsonrpc":"2.0","id":1,"method":"Demo.create","params":[]}');

        $registered = new ServiceLocatorImpl('Demo', '', '1.0');

        $this->assertTrue($request->getRpcMethod()->getServiceLocator()->equals($registered));
    }

    private function decodeRequest(string $content): \kuiper\rpc\message\RpcRequestInterface
    {
        return $this->codec->decodeRequest(new HttpTransportRequest('https://rpc.test/rpc', 'POST', $content, []));
    }
}
