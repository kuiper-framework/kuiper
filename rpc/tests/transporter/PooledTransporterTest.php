<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\transporter;

use kuiper\rpc\exception\ConnectionException;
use kuiper\rpc\transporter\PooledSession;
use kuiper\rpc\transporter\PooledTransporter;
use kuiper\rpc\transporter\TransporterInterface;
use kuiper\rpc\transporter\message\TcpTransportRequest;
use kuiper\rpc\transporter\message\TcpTransportResponse;
use kuiper\rpc\transporter\message\TransportRequestInterface;
use kuiper\rpc\transporter\message\TransportResponseInterface;
use kuiper\swoole\exception\PoolClosedException;
use kuiper\swoole\pool\PoolInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PooledTransporterTest extends TestCase
{
    private PoolInterface&MockObject $pool;
    private TransporterInterface&MockObject $delegate;
    private PooledTransporter $transporter;

    protected function setUp(): void
    {
        $this->pool = $this->createMock(PoolInterface::class);
        $this->delegate = $this->createMock(TransporterInterface::class);
        $this->transporter = new PooledTransporter($this->pool, $this->delegate);
    }

    public function testSendTakesConnectionFromPoolAndReleasesOnSuccess(): void
    {
        $request = new TcpTransportRequest('{"jsonrpc":"2.0"}');
        $response = new TcpTransportResponse('{"jsonrpc":"2.0","result":{}}');
        $connection = 'socket-resource';

        $this->pool->expects($this->once())->method('take')->willReturn($connection);
        $this->delegate->expects($this->once())
            ->method('sendDirect')
            ->with($connection, $request)
            ->willReturn($response);
        $this->pool->expects($this->once())->method('release')->with($connection);

        $result = $this->transporter->send($request);

        $this->assertSame($response, $result);
    }

    public function testSendReleasesConnectionOnError(): void
    {
        $request = new TcpTransportRequest('{"jsonrpc":"2.0"}');
        $connection = 'socket-resource';

        $this->pool->expects($this->once())->method('take')->willReturn($connection);
        $this->delegate->expects($this->once())
            ->method('sendDirect')
            ->willThrowException(new ConnectionException($this->delegate, 'Connection failed'));
        // On error, the broken connection is discarded (not returned to pool)
        $this->pool->expects($this->once())->method('discard')->with($connection);

        $this->expectException(ConnectionException::class);
        $this->transporter->send($request);
    }

    public function testCloseClosesPool(): void
    {
        $this->pool->expects($this->once())->method('close');
        $this->transporter->close();
    }
}
