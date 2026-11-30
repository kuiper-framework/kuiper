<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

/**
 * 文档示例 MockHttpClient 类 - 用于测试工厂 Bean.
 */
class MockHttpClient
{
    private string $baseUri;
    private int $instanceId;

    public function __construct(string $baseUri, int $instanceId = 1)
    {
        $this->baseUri = $baseUri;
        $this->instanceId = $instanceId;
    }

    public function getBaseUri(): string
    {
        return $this->baseUri;
    }

    public function getInstanceId(): int
    {
        return $this->instanceId;
    }
}
