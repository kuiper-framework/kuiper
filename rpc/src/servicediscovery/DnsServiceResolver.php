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

namespace kuiper\rpc\servicediscovery;

use kuiper\rpc\message\ServiceLocatorInterface;
use kuiper\rpc\servicediscovery\dns\DnsResolverInterface;
use kuiper\rpc\servicediscovery\dns\NativeDnsResolver;
use kuiper\rpc\servicediscovery\dns\NetDns2Resolver;
use kuiper\rpc\transporter\Endpoint;

/**
 * 通过 DNS 把服务定位器解析成一组服务端点.
 *
 * 主机名由可配置的模板生成，支持以下占位符：
 *
 * - `{namespace}`: 服务命名空间
 * - `{name}`: 服务名称
 * - `{version}`: 服务版本
 * - `{app}`: 服务名称按 `.` 拆分后的第一段
 * - `{server}`: 服务名称按 `.` 拆分后的最后一段
 *
 * 模板渲染结果会统一转成小写；如果要使用 SRV 记录，
 * 可以通过 {@see DnsServiceResolver::$queryPrefix} 补上 `_service._proto.` 这样的前缀.
 */
class DnsServiceResolver implements ServiceResolverInterface
{
    public const DEFAULT_HOSTNAME_TEMPLATE = '{namespace}-{server}';

    /**
     * @param DnsResolverInterface $dnsResolver      DNS 解析器
     * @param string               $hostnameTemplate 主机名模板，支持 `{namespace}`、`{name}`、
     *                                               `{version}`、`{app}`、`{server}` 占位符
     * @param string               $protocol         生成的 Endpoint 协议，默认 `http`
     *                                               （客户端 CodecRegistry 只有 HTTP codec，
     *                                               生成 tcp endpoint 会在 codec 查找时报错）
     * @param string               $queryPrefix      追加在主机名前的查询前缀，SRV 记录一般
     *                                               需要 `_service._proto.` 这样的前缀
     */
    public function __construct(
        private readonly DnsResolverInterface $dnsResolver,
        private readonly string $hostnameTemplate = self::DEFAULT_HOSTNAME_TEMPLATE,
        private readonly string $protocol = 'http',
        private readonly string $queryPrefix = '',
    ) {
    }

    /**
     * 创建 DNS 解析器，优先使用 netdns2 扩展（解析更可靠），扩展未安装时自动回退到原生实现.
     */
    public static function create(
        string $hostnameTemplate = self::DEFAULT_HOSTNAME_TEMPLATE,
        string $protocol = 'http',
        string $queryPrefix = '',
    ): self {
        $dnsResolver = class_exists('Net_DNS2_Resolver')
            ? new NetDns2Resolver()
            : new NativeDnsResolver();

        return new self($dnsResolver, $hostnameTemplate, $protocol, $queryPrefix);
    }

    /**
     * {@inheritdoc}
     */
    public function resolve(ServiceLocatorInterface $serviceLocator): ?ServiceEndpoint
    {
        $records = $this->dnsResolver->resolve($this->buildHostname($serviceLocator));
        if ([] === $records) {
            return null;
        }

        $endpoints = [];
        foreach ($records as $record) {
            $endpoints[] = new Endpoint(
                $this->protocol,
                $record['target'],
                $record['port'],
                null,
                null,
                ['weight' => $record['weight']],
            );
        }

        return new ServiceEndpoint($endpoints);
    }

    /**
     * 根据服务定位器渲染要查询的主机名.
     */
    protected function buildHostname(ServiceLocatorInterface $serviceLocator): string
    {
        $name = $serviceLocator->getName();
        $segments = explode('.', $name);
        $firstSegment = $segments[0] ?? $name;
        $lastSegment = end($segments);
        if (false === $lastSegment || '' === $lastSegment) {
            $lastSegment = $name;
        }

        $hostname = strtr($this->hostnameTemplate, [
            '{namespace}' => $serviceLocator->getNamespace(),
            '{name}' => $name,
            '{version}' => $serviceLocator->getVersion(),
            '{app}' => $firstSegment,
            '{server}' => $lastSegment,
        ]);

        return $this->queryPrefix.strtolower(trim($hostname));
    }
}
