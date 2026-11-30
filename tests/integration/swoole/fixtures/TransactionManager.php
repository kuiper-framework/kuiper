<?php

declare(strict_types=1);

namespace kuiper\integration\swoole\fixtures;

use kuiper\swoole\coroutine\Coroutine;

/**
 * 文档示例 TransactionManager 类 - 用于测试 defer 功能
 */
class TransactionManager
{
    public function begin(MockPdo $db): void
    {
        $db->beginTransaction();

        Coroutine::defer(function () use ($db) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
        });
    }

    public function commit(MockPdo $db): void
    {
        if ($db->inTransaction()) {
            $db->commit();
        }
    }
}
