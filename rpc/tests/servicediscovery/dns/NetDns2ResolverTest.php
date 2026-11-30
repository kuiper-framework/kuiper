<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\servicediscovery\dns;

use kuiper\rpc\servicediscovery\dns\NetDns2Resolver;
use PHPUnit\Framework\TestCase;

class NetDns2ResolverTest extends TestCase
{
    public function testThrowsClearExceptionWhenExtensionMissing(): void
    {
        if (class_exists('Net_DNS2_Resolver')) {
            $this->markTestSkipped('netdns2 扩展已安装，无法验证降级路径');
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('netdns2 extension is required');

        new NetDns2Resolver();
    }

    public function testResolveNormalizesRecordsFromInjectedResolver(): void
    {
        // 注入一个模拟 netdns2 query 行为的对象，验证记录归一化逻辑
        $fake = new class {
            /**
             * @return object
             */
            public function query(string $hostname, string $type): object
            {
                return new class {
                    /**
                     * @var list<object>
                     */
                    public array $answer;
                };
            }
        };
        $resolver = new NetDns2Resolver($fake);

        $this->assertSame([], $resolver->resolve('demo.example.com'));
    }

    public function testInvalidResolverObjectIsRejected(): void
    {
        $resolver = new NetDns2Resolver(new \stdClass());

        $this->expectException(\RuntimeException::class);
        $resolver->resolve('demo.example.com');
    }
}
