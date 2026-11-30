<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

/**
 * 文档示例 Request 类 - 用于测试 Factory 作用域.
 */
class Request
{
    private string $method;
    private string $uri;

    public function __construct(string $method = 'GET', string $uri = '/')
    {
        $this->method = $method;
        $this->uri = $uri;
    }

    public static function createFromGlobals(): self
    {
        return new self($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getUri(): string
    {
        return $this->uri;
    }
}
