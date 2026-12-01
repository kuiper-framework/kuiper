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

namespace kuiper\http\client\attribute;

use kuiper\di\attribute\Component;
use kuiper\di\MetadataComponentInterface;

#[\Attribute(\Attribute::TARGET_CLASS)]
class HttpClient extends Component implements MetadataComponentInterface
{
    public function __construct(
        private readonly string $service = '',
        private readonly string $version = '',
        private readonly string $namespace = '',
        /** @deprecated v0.9 起不再被读取：协议由 url 的 scheme 决定，下个 major 移除 */
        private readonly string $protocol = '',
        /** @deprecated v0.9 起不再被读取：端点由 url/path 属性提供，下个 major 移除 */
        private readonly string $endpoint = '',
        private readonly string $url = '',
        private readonly string $path = '',
        private readonly string $responseParser = '',
    ) {
    }

    public function getService(): string
    {
        return $this->service;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getNamespace(): string
    {
        return $this->namespace;
    }

    /**
     * @deprecated v0.9 起不再被读取，下个 major 移除
     */
    public function getProtocol(): string
    {
        return $this->protocol;
    }

    /**
     * @deprecated v0.9 起不再被读取，下个 major 移除
     */
    public function getEndpoint(): string
    {
        return $this->endpoint;
    }

    /**
     * @return string
     */
    public function getUrl(): string
    {
        return $this->url;
    }

    /**
     * @return string
     */
    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * @return string
     */
    public function getResponseParser(): string
    {
        return $this->responseParser;
    }
}
