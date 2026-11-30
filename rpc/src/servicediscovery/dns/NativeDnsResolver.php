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
 * 基于 PHP 原生 DNS 函数的解析器.
 *
 * 优先查询 SRV 记录（例如 `_demo._tcp.example.com`），SRV 查询不到记录时，
 * 如果配置了 {@see NativeDnsResolver::$defaultPort}，则回退到 A 记录（主机名解析），
 * 把解析到的 IP 作为服务地址.
 *
 * @phpstan-import-type DnsRecord from DnsResolverInterface
 */
class NativeDnsResolver implements DnsResolverInterface
{
    /**
     * @param int|null $defaultPort A 记录回退时使用的端口，null 表示不做 A 记录回退
     */
    public function __construct(private readonly ?int $defaultPort = null)
    {
    }

    /**
     * {@inheritdoc}
     */
    public function resolve(string $hostname): array
    {
        $records = $this->resolveSrv($hostname);
        if ([] !== $records) {
            return $records;
        }

        return $this->resolveAddress($hostname);
    }

    /**
     * 查询 SRV 记录.
     *
     * @return list<DnsRecord>
     */
    private function resolveSrv(string $hostname): array
    {
        $raw = @dns_get_record($hostname, DNS_SRV);
        if (!is_array($raw)) {
            return [];
        }

        $records = [];
        foreach ($raw as $record) {
            $target = $record['target'] ?? null;
            if (!is_string($target) || '' === $target) {
                continue;
            }
            $records[] = [
                'target' => rtrim($target, '.'),
                'port' => is_numeric($record['port'] ?? null) ? (int) $record['port'] : 0,
                'weight' => is_numeric($record['weight'] ?? null) ? (int) $record['weight'] : 0,
                'ttl' => is_numeric($record['ttl'] ?? null) ? (int) $record['ttl'] : 0,
            ];
        }

        return $records;
    }

    /**
     * 回退到 A 记录（主机名解析）.
     *
     * @return list<DnsRecord>
     */
    private function resolveAddress(string $hostname): array
    {
        if (null === $this->defaultPort) {
            return [];
        }

        $addresses = gethostbynamel($hostname);
        if (!is_array($addresses)) {
            return [];
        }

        $records = [];
        foreach ($addresses as $address) {
            $records[] = [
                'target' => $address,
                'port' => $this->defaultPort,
                'weight' => 0,
                'ttl' => 0,
            ];
        }

        return $records;
    }
}
