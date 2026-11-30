<?php

declare(strict_types=1);

namespace kuiper\integration\swoole\fixtures;

use kuiper\swoole\coroutine\Coroutine;

/**
 * 文档示例 DatabaseClient 类 - 用于测试协程检测
 */
class DatabaseClient
{
    public function query(string $sql): array
    {
        if (Coroutine::isEnabled()) {
            // 使用协程客户端
            return $this->queryInCoroutine($sql);
        } else {
            // 使用同步客户端
            return $this->querySync($sql);
        }
    }

    private function queryInCoroutine(string $sql): array
    {
        // 协程查询逻辑
        return ['coroutine' => true, 'sql' => $sql];
    }

    private function querySync(string $sql): array
    {
        // 同步查询逻辑
        return ['coroutine' => false, 'sql' => $sql];
    }
}
