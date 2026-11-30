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

namespace kuiper\rpc\attribute;

use kuiper\di\attribute\Component;
use kuiper\di\MetadataComponentInterface;

#[\Attribute(\Attribute::TARGET_CLASS)]
class RpcClient extends Component implements MetadataComponentInterface
{
    /**
     * 参数顺序与 v0.8 保持一致（service, version, ns），避免 v0.8 升级时位置传参静默改变语义。
     *
     * v0.8: (service, version, ns, protocol, endpoint, name)
     * v0.9: (service, version, ns, serialization, name, protocol, endpoint)
     */
    public function __construct(
        private readonly string $service = '',
        private readonly string $version = '',
        private readonly string $ns = '',
        private readonly string $serialization = 'jsonrpc',
        ?string $name = null,
        // v0.8 兼容：v0.8 的 RpcClient 带 protocol 与 endpoint，v0.9 早期版本移除了它们，
        // 导致 v0.8 项目的 #[RpcClient(endpoint: ...)] 直接报“未知命名参数”。
        // 这里保留为可选参数：endpoint 仍作为服务地址的默认值生效（优先级低于环境变量）。
        private readonly string $protocol = '',
        private readonly string $endpoint = '',
    ) {
        parent::__construct($name);
    }

    public function getNs(): string
    {
        return $this->ns;
    }

    /**
     * v0.8 的方法名，保留以兼容读取该属性的代码.
     */
    public function getNamespace(): string
    {
        return $this->ns;
    }

    /**
     * v0.8 的方法名：服务地址（未设置时为空串）.
     */
    public function getEndpoint(): string
    {
        return $this->endpoint;
    }

    /**
     * v0.8 的方法名：传输协议（未设置时为空串）.
     */
    public function getProtocol(): string
    {
        return $this->protocol;
    }

    public function getService(): string
    {
        return $this->service;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getSerialization(): string
    {
        return $this->serialization;
    }
}
