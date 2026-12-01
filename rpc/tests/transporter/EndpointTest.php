<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\transporter;

use kuiper\rpc\transporter\Endpoint;
use PHPUnit\Framework\TestCase;

class EndpointTest extends TestCase
{
    public function testFromAddressCreatesTcpEndpoint(): void
    {
        $endpoint = Endpoint::fromAddress('127.0.0.1:8080');

        $this->assertEquals('tcp', $endpoint->getProtocol());
        $this->assertEquals('127.0.0.1', $endpoint->getHost());
        $this->assertEquals(8080, $endpoint->getPort());
    }

    public function testFromAddressParsesIpv6Address(): void
    {
        // 原实现 explode(':') 对多冒号的 IPv6 地址会拆错端口
        $endpoint = Endpoint::fromAddress('[::1]:8080');

        $this->assertEquals('tcp', $endpoint->getProtocol());
        $this->assertEquals('[::1]', $endpoint->getHost());
        $this->assertEquals(8080, $endpoint->getPort());
    }

    public function testFromAddressRejectsPortOnly(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Endpoint::fromAddress(':8080');
    }

    public function testFromStringCreatesHttpEndpoint(): void
    {
        $endpoint = Endpoint::fromString('http://127.0.0.1:8080');

        $this->assertEquals('http', $endpoint->getProtocol());
        $this->assertEquals('127.0.0.1', $endpoint->getHost());
        $this->assertEquals(8080, $endpoint->getPort());
    }

    public function testEquals(): void
    {
        $endpoint1 = new Endpoint('http', '127.0.0.1', 8080);
        $endpoint2 = new Endpoint('http', '127.0.0.1', 8080);
        $endpoint3 = new Endpoint('http', '127.0.0.1', 9090);

        $this->assertTrue($endpoint1->equals($endpoint2));
        $this->assertFalse($endpoint1->equals($endpoint3));
    }

    public function testFromStringKeepsPath(): void
    {
        $endpoint = Endpoint::fromString('http://127.0.0.1:8080/rpc');

        $this->assertSame('/rpc', $endpoint->getPath());
        $this->assertSame('http://127.0.0.1:8080/rpc', (string) $endpoint);
    }

    public function testPathIsOptional(): void
    {
        $endpoint = new Endpoint('http', '127.0.0.1', 8080);

        $this->assertNull($endpoint->getPath());
        $this->assertSame('http://127.0.0.1:8080', (string) $endpoint);
    }

    public function testPathIsPartOfIdentity(): void
    {
        $endpoint = Endpoint::fromString('http://127.0.0.1:8080');

        $this->assertTrue($endpoint->withPath('/')->equals(Endpoint::fromString('http://127.0.0.1:8080/')));
        $this->assertFalse($endpoint->withPath('/rpc')->equals($endpoint->withPath('/api')));
        $this->assertSame('https://127.0.0.1:8080/rpc?x=1', (string) Endpoint::fromString('https://127.0.0.1:8080/rpc?x=1'));
    }

    public function testFromStringWithOptions(): void
    {
        $endpoint = Endpoint::fromString('http://127.0.0.1:8080?pool_size=10&timeout=5');

        $this->assertEquals(10, $endpoint->getOption('pool_size'));
        $this->assertEquals('5', $endpoint->getOption('timeout'));
    }
}
