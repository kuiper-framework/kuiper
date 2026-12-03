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

namespace kuiper\rpc\transporter;

final class Endpoint
{
    /**
     * @param array<mixed> $options
     */
    public function __construct(
        private readonly string $protocol,
        private readonly string $host,
        private readonly int $port,
        private readonly ?float $connectTimeout = null,
        private readonly ?float $receiveTimeout = null,
        private readonly array $options = [],
        private readonly ?string $path = null,
    ) {
    }

    /**
     * HTTP 路径（如 `/rpc`）；TCP endpoint 没有路径.
     */
    public function getPath(): ?string
    {
        return $this->path;
    }

    public function withPath(string $path): self
    {
        return new self($this->protocol, $this->host, $this->port, $this->connectTimeout, $this->receiveTimeout, $this->options, $path);
    }

    /**
     * 换主机名（零配置寻址时用服务命名空间补齐空 host）.
     */
    public function withHost(string $host): self
    {
        return new self($this->protocol, $host, $this->port, $this->connectTimeout, $this->receiveTimeout, $this->options, $this->path);
    }

    /**
     * 换端口.
     */
    public function withPort(int $port): self
    {
        return new self($this->protocol, $this->host, $port, $this->connectTimeout, $this->receiveTimeout, $this->options, $this->path);
    }

    public function getProtocol(): string
    {
        return $this->protocol;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getPort(): int
    {
        return $this->port;
    }

    public function getConnectTimeout(): ?float
    {
        return $this->connectTimeout;
    }

    public function getReceiveTimeout(): ?float
    {
        return $this->receiveTimeout;
    }

    /**
     * @return array<mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    public function getOption(string $name): mixed
    {
        return $this->options[$name] ?? null;
    }

    public function getAddress(): string
    {
        return $this->host.':'.$this->port;
    }

    public function equals(self $other): bool
    {
        return $this->protocol === $other->protocol
            && $this->host === $other->host
            && $this->port === $other->port
            && $this->connectTimeout === $other->connectTimeout
            && $this->receiveTimeout === $other->receiveTimeout
            && $this->options === $other->options
            && $this->path === $other->path;
    }

    public function __toString(): string
    {
        $query = http_build_query($this->options);

        return sprintf(
            '%s://%s:%d%s%s',
            $this->protocol,
            $this->host,
            $this->port,
            $this->path ?? '',
            $query ? '?'.$query : ''
        );
    }

    /**
     * Parse a simple host:port address (always uses TCP protocol).
     * Use this for raw TCP addresses like "127.0.0.1:8080".
     *
     * For full URIs with scheme and query parameters, use fromString().
     */
    public static function fromAddress(string $address): self
    {
        // strrpos 取最后一个冒号，兼容 IPv6 地址（如 [::1]:8080）；
        // explode(':') 对多冒号地址会拆错端口甚至 Undefined offset
        $pos = strrpos($address, ':');
        if (false === $pos || 0 === $pos) {
            throw new \InvalidArgumentException("invalid server address '$address'");
        }

        return new self('tcp', substr($address, 0, $pos), (int) substr($address, $pos + 1));
    }

    public static function fromString(string $uri): self
    {
        $parts = parse_url($uri);
        $options = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $options);
        }

        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        $port = $parts['port'] ?? 0;

        // Apply default ports for well-known protocols when port is not specified
        if (0 === $port) {
            $port = match ($scheme) {
                'http' => 80,
                'https' => 443,
                default => 0,
            };
        }

        return new self($scheme, $host, $port, null, null, $options, $parts['path'] ?? null);
    }
}
