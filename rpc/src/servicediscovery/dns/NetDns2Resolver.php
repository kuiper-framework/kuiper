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
 * 基于 netdns2 扩展的解析器.
 *
 * netdns2 扩展是可选依赖：只有在系统里安装了 netdns2（`class_exists('Net_DNS2_Resolver')`
 * 可用）时才能使用本类；扩展缺失时构造会抛出 {@see \RuntimeException}，
 * 也可以通过 {@see DnsServiceResolver::create()} 自动回退到 {@see NativeDnsResolver}.
 *
 * 为了在没有安装扩展的环境下保持静态分析可用，这里通过对象方法/属性动态访问 netdns2，
 * 运行时的约束由构造参数的 `is_callable` 检查保证.
 *
 * @phpstan-import-type DnsRecord from DnsResolverInterface
 */
class NetDns2Resolver implements DnsResolverInterface
{
    private readonly object $resolver;

    /**
     * @param object|null $resolver netdns2 的解析器实例（通常是 `\Net_DNS2_Resolver`）；
     *                              传 null 时按默认参数自动创建
     *
     * @throws \RuntimeException netdns2 扩展未安装，且没有显式提供解析器实例
     */
    public function __construct(?object $resolver = null)
    {
        if (null === $resolver) {
            if (!class_exists('Net_DNS2_Resolver')) {
                throw new \RuntimeException('netdns2 extension is required for '.static::class.', fallback to '.NativeDnsResolver::class.' instead');
            }
            $class = 'Net_DNS2_Resolver';
            $resolver = new $class();
        }

        $this->resolver = $resolver;
    }

    /**
     * {@inheritdoc}
     */
    public function resolve(string $hostname): array
    {
        $query = [$this->resolver, 'query'];
        if (!is_callable($query)) {
            throw new \RuntimeException('Invalid netdns2 resolver, expected a `\Net_DNS2_Resolver` instance, got '.get_debug_type($this->resolver));
        }

        $response = $query($hostname, 'SRV');
        if (!is_object($response)) {
            return [];
        }

        $answer = get_object_vars($response)['answer'] ?? null;
        if (!is_array($answer)) {
            return [];
        }

        $records = [];
        foreach ($answer as $record) {
            if (!is_object($record)) {
                continue;
            }
            $values = get_object_vars($record);
            $target = $values['target'] ?? null;
            if (!is_string($target) || '' === $target) {
                continue;
            }
            $records[] = [
                'target' => rtrim($target, '.'),
                'port' => is_numeric($values['port'] ?? null) ? (int) $values['port'] : 0,
                'weight' => is_numeric($values['weight'] ?? null) ? (int) $values['weight'] : 0,
                'ttl' => is_numeric($values['ttl'] ?? null) ? (int) $values['ttl'] : 0,
            ];
        }

        return $records;
    }
}
