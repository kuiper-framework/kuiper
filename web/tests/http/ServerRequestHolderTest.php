<?php

declare(strict_types=1);

namespace kuiper\web\test\http;

use kuiper\swoole\coroutine\Coroutine;
use kuiper\web\http\ServerRequestHolder;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

class ServerRequestHolderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // 清除之前的请求状态
        ServerRequestHolder::clearRequest();
    }

    protected function tearDown(): void
    {
        // 清理测试后的请求状态
        ServerRequestHolder::clearRequest();
        parent::tearDown();
    }

    public function testSetAndGetRequest()
    {
        $request = $this->createMock(ServerRequestInterface::class);
        ServerRequestHolder::setRequest($request);

        $retrieved = ServerRequestHolder::getRequest();
        $this->assertSame($request, $retrieved);
    }

    public function testGetRequestWhenNotSet()
    {
        $request = ServerRequestHolder::getRequest();
        $this->assertNull($request);
    }

    public function testClearRequest()
    {
        $request = $this->createMock(ServerRequestInterface::class);
        ServerRequestHolder::setRequest($request);
        $this->assertSame($request, ServerRequestHolder::getRequest());

        ServerRequestHolder::clearRequest();
        $this->assertNull(ServerRequestHolder::getRequest());
    }

    public function testMultipleRequestsInSameContext()
    {
        $request1 = $this->createMock(ServerRequestInterface::class);
        $request2 = $this->createMock(ServerRequestInterface::class);

        ServerRequestHolder::setRequest($request1);
        $this->assertSame($request1, ServerRequestHolder::getRequest());

        ServerRequestHolder::setRequest($request2);
        $this->assertSame($request2, ServerRequestHolder::getRequest());
    }
}
