<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

/**
 * 文档示例 HttpClientFactory 类 - 用于测试工厂 Bean.
 */
class HttpClientFactory
{
    private int $counter = 0;

    public function createClient(array $config): MockHttpClient
    {
        ++$this->counter;

        return new MockHttpClient($config['base_uri'] ?? 'https://api.example.com', $this->counter);
    }

    public function getCounter(): int
    {
        return $this->counter;
    }
}
