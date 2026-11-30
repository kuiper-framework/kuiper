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

namespace kuiper\rpc\transporter\message;

class HttpTransportRequest implements TransportRequestInterface
{
    /**
     * @param array<mixed> $headers
     */
    public function __construct(
        private readonly string $uri,
        private readonly string $method,
        private readonly string $content,
        private readonly array $headers,
    ) {
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function getMetadata(): array
    {
        return $this->headers;
    }

    public function getUri(): string
    {
        return $this->uri;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    /**
     * @return array<mixed>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getHeader(string $name): ?string
    {
        $value = $this->headers[$name] ?? null;

        return is_string($value) ? $value : null;
    }
}
