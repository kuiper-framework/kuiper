<?php

declare(strict_types=1);

namespace kuiper\http\client\tests;

use kuiper\http\client\HttpClientFactory;
use kuiper\swoole\pool\PoolFactory;
use PHPUnit\Framework\TestCase;

/**
 * 根因 ⑤：HTTP 客户端的 `timeout` / `connect_timeout` 默认值处理.
 *
 * 修复前 `HttpClientFactory::create()` 用 `isset($options['timeout'], $options['connect_timeout'])`
 * 同时判断两个参数：`isset()` 要求全部参数都不为 null 才返回 true，所以
 * `!isset(...)` 在**任一**参数缺失时都为 true——于是「只配 timeout」时反而会
 * 进入分支，把已配置的 timeout 覆盖回默认值 60.0。
 *
 * 修复后两个参数各自独立处理：配了就用配的，没配的取各自默认值。
 */
class HttpClientFactoryTimeoutTest extends TestCase
{
    /**
     * 什么都不配：两个超时都取默认值.
     */
    public function testBothTimeoutsFallBackToDefaults(): void
    {
        $config = $this->createConfig([]);

        self::assertSame(HttpClientFactory::DEFAULT_TIMEOUT, $config['timeout']);
        self::assertSame(HttpClientFactory::DEFAULT_TIMEOUT, $config['connect_timeout']);
    }

    /**
     * 只配 timeout：timeout 保持配置值，connect_timeout 按 timeout 推导.
     */
    public function testTimeoutOnlyIsPreserved(): void
    {
        $config = $this->createConfig(['timeout' => 5.0]);

        self::assertSame(5.0, $config['timeout']);
        self::assertSame(5.0, $config['connect_timeout']);
    }

    /**
     * 只配 connect_timeout：connect_timeout 保持配置值，timeout 取默认值.
     */
    public function testConnectTimeoutOnlyIsPreserved(): void
    {
        $config = $this->createConfig(['connect_timeout' => 2.0]);

        self::assertSame(HttpClientFactory::DEFAULT_TIMEOUT, $config['timeout']);
        self::assertSame(2.0, $config['connect_timeout']);
    }

    /**
     * 两个都配：各自保持配置值，互不覆盖.
     */
    public function testBothTimeoutsArePreserved(): void
    {
        $config = $this->createConfig(['timeout' => 5.0, 'connect_timeout' => 2.0]);

        self::assertSame(5.0, $config['timeout']);
        self::assertSame(2.0, $config['connect_timeout']);
    }

    /**
     * 非法值（空字符串 / 非数值）回落到默认值，不把垃圾值透传给 Guzzle.
     */
    public function testInvalidTimeoutFallsBackToDefault(): void
    {
        $config = $this->createConfig(['timeout' => 'not-a-number', 'connect_timeout' => '']);

        self::assertSame(HttpClientFactory::DEFAULT_TIMEOUT, $config['timeout']);
        self::assertSame(HttpClientFactory::DEFAULT_TIMEOUT, $config['connect_timeout']);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function createConfig(array $options): array
    {
        $factory = new HttpClientFactory(new PoolFactory(false));
        $client = $factory->create($options);
        $config = $client->getConfig();
        self::assertIsArray($config);

        return $config;
    }
}
