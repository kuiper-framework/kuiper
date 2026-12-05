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

namespace kuiper\task\beanstalk;

use PHPUnit\Framework\TestCase;

class SrvEndpointResolverTest extends TestCase
{
    public function testResolveStripsDnsTrailingDotAndFiltersPort(): void
    {
        $resolver = new SrvEndpointResolver('_beanstalk._tcp.svc.cluster.local', 11300, static fn (string $query, int $type): array => [
            // CoreDNS 的 SRV target 带尾点
            ['host' => 'pod-0.svc.cluster.local.', 'port' => 11300, 'target' => 'pod-0.svc.cluster.local.'],
            ['host' => 'pod-1.svc.cluster.local.', 'port' => 11300, 'target' => 'pod-1.svc.cluster.local.'],
        ]);

        self::assertSame([
            ['host' => 'pod-0.svc.cluster.local', 'port' => 11300],
            ['host' => 'pod-1.svc.cluster.local', 'port' => 11300],
        ], $resolver->resolve());
    }

    public function testResolveSkipsRecordsOnOtherPortsAndEmptyTargets(): void
    {
        $resolver = new SrvEndpointResolver('_beanstalk._tcp.svc', 11300, static fn (string $query, int $type): array => [
            ['port' => 80, 'target' => 'web.svc'], // 端口不符：跳过
            ['port' => 11300, 'target' => ''], // 空 target：跳过
            ['port' => 11300, 'target' => 'beanstalk-0.svc.'],
        ]);

        self::assertSame([
            ['host' => 'beanstalk-0.svc', 'port' => 11300],
        ], $resolver->resolve());
    }

    public function testResolveReturnsEmptyArrayWhenLookupFails(): void
    {
        // dns_get_record 对不存在记录返回 false：解析为空列表
        // （消费编排组件把空结果视作 DNS 抖动，保持现有槽位不变）
        $resolver = new SrvEndpointResolver('_beanstalk._tcp.missing', 11300, static fn (string $query, int $type): false => false);

        self::assertSame([], $resolver->resolve());
    }

    public function testResolvePassesQueryNameAndSrvType(): void
    {
        $captured = null;
        $resolver = new SrvEndpointResolver('_beanstalk._tcp.svc', 11300, static function (string $query, int $type) use (&$captured): array {
            $captured = [$query, $type];

            return [];
        });
        $resolver->resolve();

        self::assertSame(['_beanstalk._tcp.svc', DNS_SRV], $captured);
        self::assertSame('_beanstalk._tcp.svc', $resolver->getName());
    }
}
