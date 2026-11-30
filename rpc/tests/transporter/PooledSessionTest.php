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

namespace kuiper\rpc\tests\transporter;

use kuiper\rpc\transporter\message\TcpTransportRequest;
use kuiper\rpc\transporter\message\TcpTransportResponse;
use kuiper\rpc\transporter\PooledSession;
use kuiper\rpc\transporter\TransporterInterface;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use kuiper\swoole\pool\PoolInterface;

/**
 * PooledSession（连接池会话）：
 * send() 必须通过 delegate 发送报文，成功后归还连接、失败时丢弃连接并抛出错误.
 */
class PooledSessionTest extends TestCase
{
    private PoolInterface&MockObject $pool;

    private TransporterInterface&MockObject $transporter;

    protected function setUp(): void
    {
        $this->pool = $this->createMock(PoolInterface::class);
        $this->transporter = $this->createMock(TransporterInterface::class);
    }

    private function createSession(): PooledSession
    {
        return new PooledSession(
            $this->pool,
            'connection-resource',
            $this->transporter,
            new TcpTransportRequest('ping')
        );
    }

    public function testSendDelegatesToSendDirectAndReleasesConnection(): void
    {
        $response = new TcpTransportResponse('pong');

        $this->transporter->expects($this->once())
            ->method('sendDirect')
            ->with('connection-resource', new TcpTransportRequest('ping'))
            ->willReturn($response);
        $this->pool->expects($this->once())->method('release')->with('connection-resource');
        $this->pool->expects($this->never())->method('discard');

        $session = $this->createSession();

        $this->assertSame($response, $session->send());
        $this->assertSame($response, $session->getResponse());
        $this->assertSame('pong', $session->getContent());
        $this->assertSame([], $session->getMetadata());
    }

    public function testSendDiscardsConnectionAndRethrowsOnError(): void
    {
        $this->transporter->expects($this->once())
            ->method('sendDirect')
            ->willThrowException(new \RuntimeException('connection broken'));
        $this->pool->expects($this->once())->method('discard')->with('connection-resource');
        $this->pool->expects($this->never())->method('release');

        $session = $this->createSession();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('connection broken');

        try {
            $session->send();
        } finally {
            $this->assertNull($session->getResponse());
            $this->assertSame('', $session->getContent());
        }
    }

    public function testDelegatesResponseValuesBeforeSend(): void
    {
        $session = $this->createSession();

        // 未发送前响应内容为空字符串、元数据为空数组
        $this->assertNull($session->getResponse());
        $this->assertSame('', $session->getContent());
        $this->assertSame([], $session->getMetadata());
    }

    public function testResponseMetadataIsExposedAfterSend(): void
    {
        $response = new TcpTransportResponse('pong', ['duration_ms' => 1.5]);

        $this->transporter->method('sendDirect')->willReturn($response);
        $this->pool->expects($this->once())->method('release');

        $session = $this->createSession();
        $session->send();

        $this->assertSame(['duration_ms' => 1.5], $session->getMetadata());
    }
}
