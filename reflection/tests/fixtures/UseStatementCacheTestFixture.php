<?php

declare(strict_types=1);

namespace kuiper\reflection\fixtures;

use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * 用于测试 UseStatementCache 的 fixture 文件.
 */
class UseStatementCacheTestFixture
{
    public function testMethod(TestCase $testCase, CacheItemPoolInterface $cache, LoggerInterface $logger): void
    {
        // 这个文件包含多个 use statements 用于测试缓存功能
    }
}
