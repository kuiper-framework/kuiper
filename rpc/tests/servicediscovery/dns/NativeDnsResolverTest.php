<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\servicediscovery\dns;

use kuiper\rpc\servicediscovery\dns\NativeDnsResolver;
use PHPUnit\Framework\TestCase;

class NativeDnsResolverTest extends TestCase
{
    public function testUnresolvableHostnameReturnsEmptyList(): void
    {
        // `.invalid` 是保留 TLD，SRV 查询必然失败
        $resolver = new NativeDnsResolver();

        $this->assertSame([], $resolver->resolve('no-such-service.invalid'));
    }

    public function testAddressFallbackUsesDefaultPort(): void
    {
        $addresses = gethostbynamel('localhost');
        if ([] === $addresses) {
            $this->markTestSkipped('localhost 无法解析出 IPv4 地址');
        }

        $resolver = new NativeDnsResolver(8080);
        $records = $resolver->resolve('localhost');

        $this->assertNotEmpty($records);
        foreach ($records as $record) {
            $this->assertSame(8080, $record['port']);
            $this->assertNotSame('', $record['target']);
        }
    }

    public function testNoAddressFallbackWithoutDefaultPort(): void
    {
        $resolver = new NativeDnsResolver();
        $records = $resolver->resolve('localhost');

        // 没有配置默认端口时不做 A 记录回退，SRV 查不到记录就返回空
        $this->assertSame([], $records);
    }
}
