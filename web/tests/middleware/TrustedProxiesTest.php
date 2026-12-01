<?php

declare(strict_types=1);

namespace kuiper\web\test\middleware;

use kuiper\helper\Config;
use kuiper\web\middleware\RemoteAddress;
use kuiper\web\WebConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

/**
 * RemoteAddress 可信代理解析的回归测试.
 *
 * 覆盖审核指出的三个问题：
 * - R2：框架没有任何配置入口设置可信代理（trusted_proxies 装配期绑定）
 * - F1：配置可信代理后 XFF 仍取最左值可伪造（应从右向左跳过可信代理链）
 * - F2：私网客户端 IP 被 NO_PRIV_RANGE 过滤，k8s Pod IP 场景限流键聚合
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

    public function testForwardedForIsIgnoredWithoutTrustedProxies(): void
    {
        $request = $this->createRequest('10.9.8.7', '203.0.113.5');

        $this->assertSame('10.9.8.7', RemoteAddress::getClientIp($request));
    }

    public function testForgedLeftmostForwardedForIsNotTrusted(): void
    {
        // nginx proxy_add_x_forwarded_for 追加语义：客户端先伪造 1.1.1.1，
        // 代理把真实客户端 198.51.100.5 追加到最右。旧实现取最左值，
        // 伪造的 1.1.1.1 会变成限流键
        RemoteAddress::setTrustedProxies(['10.9.8.7']);
        $request = $this->createRequest('10.9.8.7', '1.1.1.1, 198.51.100.5');

        $this->assertSame('198.51.100.5', RemoteAddress::getClientIp($request));
        $this->assertSame('198.51.100.5', RemoteAddress::getAll($request)[0]);
    }

    public function testTrustedProxyChainIsSkippedFromRightToLeft(): void
    {
        // XFF: client, trusted-proxy2, trusted-proxy1；REMOTE_ADDR = trusted-proxy1
        RemoteAddress::setTrustedProxies(['10.0.0.1', '10.0.0.2']);
        $request = $this->createRequest('10.0.0.1', '203.0.113.9, 10.0.0.2');

        $this->assertSame('203.0.113.9', RemoteAddress::getClientIp($request));
    }

    public function testTrustedProxyCidrIsMatched(): void
    {
        // 可信代理用 CIDR 配置：内网整段都是代理
        RemoteAddress::setTrustedProxies(['10.0.0.0/8']);
        $request = $this->createRequest('10.9.8.7', '198.51.100.10, 10.0.0.3');

        $this->assertSame('198.51.100.10', RemoteAddress::getClientIp($request));

        // 不在 CIDR 内的地址不是可信代理：不采信 XFF
        $request = $this->createRequest('192.168.1.1', '203.0.113.9');

        $this->assertSame('192.168.1.1', RemoteAddress::getClientIp($request));
    }

    public function testPrivatePodIpIsNotFilteredForRateLimit(): void
    {
        // k8s 场景：真实客户端是私网 Pod IP。限流键路径不做私网过滤，
        // 每个客户端拿到独立的限流桶；getAll（日志路径）仍过滤私网
        RemoteAddress::setTrustedProxies(['10.9.8.7']);
        $request = $this->createRequest('10.9.8.7', '10.244.1.5');

        $this->assertSame('10.244.1.5', RemoteAddress::getClientIp($request));
        $this->assertSame(['10.9.8.7'], RemoteAddress::getAll($request));
    }

    public function testRequestKeyResolverUsesUnfilteredClientIp(): void
    {
        RemoteAddress::setTrustedProxies(['10.9.8.7']);
        $request = (new \Laminas\Diactoros\ServerRequest(
            ['REMOTE_ADDR' => '10.9.8.7'],
            [],
            'http://example.com/test'
        ))->withHeader('X-Forwarded-For', '10.244.1.5');

        $resolver = new \kuiper\web\ratelimit\RequestKeyResolver('ip');

        $this->assertSame('10.244.1.5', $resolver->resolve($request));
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

    public function testWebConfigurationBindsTrustedProxiesFromConfig(): void
    {
        $this->bindTrustedProxies(['10.9.8.7', '192.168.0.0/16']);

        $request = $this->createRequest('10.9.8.7', '1.1.1.1, 203.0.113.5');
        $this->assertSame('203.0.113.5', RemoteAddress::getClientIp($request));

        // CIDR 代理也生效
        $request = $this->createRequest('192.168.10.1', '203.0.113.7');
        $this->assertSame('203.0.113.7', RemoteAddress::getClientIp($request));
    }

    public function testWebConfigurationAcceptsCommaSeparatedString(): void
    {
        $this->bindTrustedProxies('10.9.8.7, 172.16.0.0/12');

        $request = $this->createRequest('172.16.3.4', '203.0.113.6');
        $this->assertSame('203.0.113.6', RemoteAddress::getClientIp($request));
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
