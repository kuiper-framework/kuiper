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

namespace kuiper\rpc\servicediscovery\dns;

/**
 * DNS 解析器接口.
 *
 * 实现类负责把一个主机名解析成若干条服务记录，具体的记录结构由
 * {@see DnsResolverInterface::resolve()} 的返回类型约定.
 *
 * @phpstan-type DnsRecord array{target: string, port: int, weight: int, ttl: int}
 */
interface DnsResolverInterface
{
    /**
     * 解析主机名.
     *
     * @param string $hostname 待解析的主机名
     *
     * @return list<DnsRecord> 记录列表，按 DNS 返回顺序排列；没有记录时返回空数组
     */
    public function resolve(string $hostname): array;
}
