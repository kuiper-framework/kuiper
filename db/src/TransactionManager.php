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

namespace kuiper\db;

class TransactionManager implements TransactionManagerInterface
{
    public function __construct(private readonly ConnectionInterface $connection)
    {
    }

    /**
     * {@inheritdoc}
     */
    public function transaction(callable $callback): mixed
    {
        $connection = $this->connection;
        if ($connection->inTransaction()) {
            return $callback($connection);
        }
        try {
            $connection->beginTransaction();
            $ret = $callback($connection);
            $connection->commit();

            return $ret;
        } catch (\Throwable $e) {
            // commit 因连接丢失失败时 rollBack() 会抛 "There is no active transaction"
            // 替换原始异常，必须吞掉回滚自身的错误，保留根因
            try {
                $connection->rollBack();
            } catch (\Throwable) {
                // 回滚失败（如连接已断开）不影响原始异常上抛
            }
            throw $e;
        }
    }
}
