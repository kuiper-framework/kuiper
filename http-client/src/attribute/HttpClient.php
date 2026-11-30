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
        private readonly string $protocol = '',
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

    public function getProtocol(): string
    {
        return $this->protocol;
    }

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
