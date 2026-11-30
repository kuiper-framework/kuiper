<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

/**
 * 文档示例 ClientConfiguration 类 - 用于测试工厂 Bean.
 */
#[Configuration]
class ClientConfiguration
{
    #[Bean]
    public function httpClientFactory(): HttpClientFactory
    {
        return new HttpClientFactory();
    }

    #[Bean]
    public function apiClient(HttpClientFactory $factory): MockHttpClient
    {
        return $factory->createClient([
            'base_uri' => 'https://api.example.com',
        ]);
    }
}
