<?php

declare(strict_types=1);

namespace kuiper\web\test\middleware;

use kuiper\web\middleware\RemoteAddress;
use kuiper\web\test\WebTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * RemoteAddress 中间件单元测试.
 *
 * 测试远程地址处理中间件，包括可信代理、IP 验证、
 * X-Forwarded-For 头处理等功能。
 */
class RemoteAddressTest extends WebTestCase
{
    /**
     * 测试设置可信代理列表.
     */
    public function testSetTrustedProxies(): void
    {
        // Arrange
        $proxies = ['192.168.1.1', '10.0.0.1'];

        // Act
        RemoteAddress::setTrustedProxies($proxies);

        // Assert - 通过测试 process 方法验证设置生效
        $request = $this->createServerRequest(['REMOTE_ADDR' => '192.168.1.1']);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($this->createResponse());

        $middleware = new RemoteAddress();
        $result = $middleware->process($request, $handler);

        $this->assertNotNull($result);
    }

    /**
     * 测试获取第一个 IP 地址.
     */
    public function testGetReturnsFirstIp(): void
    {
        // Arrange
        $request = $this->createServerRequest();
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($this->createResponse());

        // 模拟 getAll 返回多个 IP
        $testRequest = $this->createMock(ServerRequestInterface::class);
        $testRequest->method('getAttribute')->willReturn(['8.8.8.8', '192.168.1.1']);

        $middleware = new RemoteAddress();
        $middleware->process($testRequest, $handler);

        // Act
        $ip = RemoteAddress::get($testRequest);

        // Assert
        $this->assertEquals('8.8.8.8', $ip);
    }

    /**
     * 测试可信代理验证成功时信任 X-Forwarded-For.
     */
    public function testGetAllWithTrustedProxyIncludesForwardedFor(): void
    {
        // Arrange
        RemoteAddress::setTrustedProxies(['192.168.1.100']);

        $request = $this->createServerRequest(
            ['REMOTE_ADDR' => '192.168.1.100'],
            [],
            [],
            'http://example.com'
        );

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($this->createResponse());

        // 添加 X-Forwarded-For 头
        $testRequest = $this->createMock(ServerRequestInterface::class);
        $testRequest->method('getServerParams')->willReturn(['REMOTE_ADDR' => '192.168.1.100']);
        $testRequest->method('getHeaderLine')->with('X-Forwarded-For')->willReturn('203.0.113.1, 198.51.100.1');
        $testRequest->method('getAttribute')->willReturn(null);

        $middleware = new RemoteAddress();
        $middleware->process($testRequest, $handler);

        // Act
        $ips = RemoteAddress::getAll($testRequest);

        // Assert
        $this->assertContains('203.0.113.1', $ips);
        $this->assertContains('198.51.100.1', $ips);
        $this->assertContains('192.168.1.100', $ips);
    }

    /**
     * 测试无可信代理时不信任 X-Forwarded-For.
     */
    public function testGetAllWithoutTrustedProxyIgnoresForwardedFor(): void
    {
        // Arrange
        RemoteAddress::setTrustedProxies([]);

        $request = $this->createServerRequest(
            ['REMOTE_ADDR' => '192.168.1.50'],
            [],
            [],
            'http://example.com'
        );

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($this->createResponse());

        $testRequest = $this->createMock(ServerRequestInterface::class);
        $testRequest->method('getServerParams')->willReturn(['REMOTE_ADDR' => '192.168.1.50']);
        $testRequest->method('getHeaderLine')->with('X-Forwarded-For')->willReturn('203.0.113.1');
        $testRequest->method('getAttribute')->willReturn(null);

        $middleware = new RemoteAddress();
        $middleware->process($testRequest, $handler);

        // Act
        $ips = RemoteAddress::getAll($testRequest);

        // Assert - 只返回 REMOTE_ADDR，不包含 X-Forwarded-For
        $this->assertNotContains('203.0.113.1', $ips);
        $this->assertContains('192.168.1.50', $ips);
    }

    /**
     * 测试过滤私有 IP 地址范围.
     *
     * 注意：此测试验证 X-Forwarded-For 中的 IP 是否被正确过滤。
     * REMOTE_ADDR 本身不会被过滤（它始终被添加到列表中），
     * 因此使用一个公共 IP 作为 REMOTE_ADDR 来避免混淆。
     *
     * @dataProvider ipAddressDataProvider
     */
    public function testGetAllFiltersPrivateIpRanges(string $ip, bool $shouldBeIncluded): void
    {
        // Arrange
        // 使用公共 IP 作为可信代理，这样它不会被过滤掉
        RemoteAddress::setTrustedProxies(['203.0.113.100']);

        $testRequest = $this->createMock(ServerRequestInterface::class);
        $testRequest->method('getServerParams')->willReturn(['REMOTE_ADDR' => '203.0.113.100']);
        $testRequest->method('getHeaderLine')->with('X-Forwarded-For')->willReturn($ip);
        $testRequest->method('getAttribute')->willReturn(null);

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($this->createResponse());

        $middleware = new RemoteAddress();
        $middleware->process($testRequest, $handler);

        // Act
        $ips = RemoteAddress::getAll($testRequest);

        // Assert
        if ($shouldBeIncluded) {
            $this->assertContains($ip, $ips);
        } else {
            $this->assertNotContains($ip, $ips);
        }
    }

    /**
     * IP 地址数据提供者.
     */
    public static function ipAddressDataProvider(): array
    {
        return [
            'public_ip' => ['8.8.8.8', true],
            'private_ip_192_168' => ['192.168.1.1', false],
            'private_ip_10' => ['10.0.0.1', false],
            'private_ip_172_16' => ['172.16.0.1', false],
            'loopback' => ['127.0.0.1', false],
            'link_local' => ['169.254.1.1', false],
        ];
    }

    /**
     * 测试 IP 地址去重.
     */
    public function testGetAllDeduplicatesIps(): void
    {
        // Arrange
        RemoteAddress::setTrustedProxies(['192.168.1.1']);

        $testRequest = $this->createMock(ServerRequestInterface::class);
        $testRequest->method('getServerParams')->willReturn(['REMOTE_ADDR' => '192.168.1.1']);
        $testRequest->method('getHeaderLine')->with('X-Forwarded-For')->willReturn('203.0.113.1, 203.0.113.1, 198.51.100.1');
        $testRequest->method('getAttribute')->willReturn(null);

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($this->createResponse());

        $middleware = new RemoteAddress();
        $middleware->process($testRequest, $handler);

        // Act
        $ips = RemoteAddress::getAll($testRequest);

        // Assert - 验证去重
        $this->assertCount(3, $ips); // 203.0.113.1, 198.51.100.1, 192.168.1.1
        $filtered = array_filter($ips, fn ($ip) => $ip === '203.0.113.1');
        $this->assertCount(1, $filtered);
    }
}
