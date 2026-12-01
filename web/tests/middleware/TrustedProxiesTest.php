<?php

declare(strict_types=1);

namespace kuiper\web\test\middleware;

use kuiper\helper\Config;
use kuiper\web\middleware\RemoteAddress;
use kuiper\web\WebConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

/**
 * RemoteAddress 可信代理配置入口的回归测试.
 *
 * 覆盖审核 R2：框架此前没有任何配置入口设置可信代理
 * （setTrustedProxies 全库只有测试调用），反代部署无法配置。
 */
class TrustedProxiesTest extends TestCase
{
    protected function setUp(): void
    {
        RemoteAddress::setTrustedProxies([]);
    }

    protected function tearDown(): void
    {
        RemoteAddress::setTrustedProxies([]);
    }

    public function testTrustedProxyCidrIsMatched(): void
    {
        // 可信代理用 CIDR 配置：内网整段都是代理
        RemoteAddress::setTrustedProxies(['10.0.0.0/8']);
        $request = $this->createRequest('10.9.8.7', '203.0.113.9');

        $this->assertContains('203.0.113.9', RemoteAddress::getAll($request));

        // 不在 CIDR 内的地址不是可信代理：不采信 XFF
        $request = $this->createRequest('192.168.1.1', '203.0.113.9');

        $this->assertNotContains('203.0.113.9', RemoteAddress::getAll($request));
    }

    public function testWebConfigurationBindsTrustedProxiesFromConfig(): void
    {
        $this->bindTrustedProxies(['10.9.8.7', '192.168.0.0/16']);

        $request = $this->createRequest('10.9.8.7', '203.0.113.5');
        $this->assertContains('203.0.113.5', RemoteAddress::getAll($request));

        // CIDR 代理也生效
        $request = $this->createRequest('192.168.10.1', '203.0.113.7');
        $this->assertContains('203.0.113.7', RemoteAddress::getAll($request));
    }

    public function testWebConfigurationAcceptsCommaSeparatedString(): void
    {
        $this->bindTrustedProxies('10.9.8.7, 172.16.0.0/12');

        $request = $this->createRequest('172.16.3.4', '203.0.113.6');
        $this->assertContains('203.0.113.6', RemoteAddress::getAll($request));
    }

    private function bindTrustedProxies(array|string $trustedProxies): void
    {
        $config = Config::create([
            'application' => [
                'web' => [
                    'trusted_proxies' => $trustedProxies,
                ],
            ],
        ]);
        $configuration = new WebConfiguration();
        $configuration->setConfig($config);
        $configuration->setContainerBuilder($this->createMock(\kuiper\di\ContainerBuilderInterface::class));
        $configuration->getDefinitions();
    }

    private function createRequest(string $remoteAddr, ?string $forwardedFor): ServerRequestInterface
    {
        $request = new \Laminas\Diactoros\ServerRequest(
            ['REMOTE_ADDR' => $remoteAddr],
            [],
            'http://example.com/test'
        );
        if (null !== $forwardedFor) {
            $request = $request->withHeader('X-Forwarded-For', $forwardedFor);
        }

        return $request;
    }
}
