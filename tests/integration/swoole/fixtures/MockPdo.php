<?php

declare(strict_types=1);

namespace kuiper\integration\swoole\fixtures;

/**
 * 模拟 PDO 类 - 用于测试事务管理
 */
class MockPdo
{
    private bool $inTransaction = false;
    private array $executedQueries = [];

    public function beginTransaction(): bool
    {
        $this->inTransaction = true;
        return true;
    }

    public function commit(): bool
    {
        $this->inTransaction = false;
        return true;
    }

    public function rollBack(): bool
    {
        $this->inTransaction = false;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    public function exec(string $sql): int
    {
        $this->executedQueries[] = $sql;
        return 1;
    }

    public function getExecutedQueries(): array
    {
        return $this->executedQueries;
    }
}
